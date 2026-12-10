<?php

namespace pms\extend\microApp;

use pms\helper\microApp\MicroAppException;
use pms\helper\microApp\MicroAppProtocol;
use Swoole\Process;
use Swoole\Server;
use Throwable;

/**
 * 按 microApp.json 的 workers、execution_timeout_seconds 启动后台任务进程，未声明 workers 时不启动。每个进程一次领取一个任务，交给独立子进程执行，
 * 由父进程控制超时；子进程崩溃只影响当前任务。
 */
final class MicroAppJobWorkers
{
    /** 租约在执行超时之外的余量秒数。 */
    private const LEASE_MARGIN = 15;

    public static function entry(Server $server): void
    {
        $config = MicroAppContext::manifest();
        $workers = $config['workers'] ?? null;
        if ($workers === null) {
            return;
        }
        $timeout = $config['execution_timeout_seconds'] ?? 30;
        if (!is_int($workers) || $workers < 1 || !is_int($timeout) || $timeout < 1) {
            throw new MicroAppException('microApp.json 的 workers、execution_timeout_seconds 须为正整数');
        }
        MicroAppJobs::prepare();
        for ($i = 0; $i < $workers; $i++) {
            $server->addProcess(new Process(static function () use ($timeout): void {
                self::run($timeout);
            }, false, 0, false));
        }
    }

    /** 循环领取任务，收到停止信号后结束手上的任务再退出。 */
    private static function run(int $timeout): void
    {
        $stopping = false;
        pcntl_async_signals(true);
        pcntl_signal(SIGTERM, static function () use (&$stopping): void {
            $stopping = true;
        });
        while (!$stopping) {
            try {
                $job = MicroAppJobs::claim($timeout + self::LEASE_MARGIN);
                if ($job === null) {
                    MicroAppJobs::wait(1.0);
                    continue;
                }
                MicroAppJobs::wake();
                self::supervise($job, $timeout, $stopping);
            } catch (Throwable $error) {
                self::log('后台任务进程异常：' . $error->getMessage());
                sleep(1);
            }
        }
    }

    /**
     * 在子进程执行任务并等待结束。子进程自行写入结果，未写入即退出时记为异常退出。
     * 服务停止时最多等待到 Swoole 强制结束进程之前，未完成的任务在租约到期后重新领取。
     */
    private static function supervise(array $job, int $timeout, bool &$stopping): void
    {
        $child = new Process(static function () use ($job): void {
            pcntl_signal(SIGTERM, SIG_DFL);
            self::execute($job);
        }, false, 0, true);
        $pid = $child->start();
        if ($pid === false) {
            throw new MicroAppException('后台任务子进程启动失败：' . swoole_strerror(swoole_errno()));
        }
        $deadline = microtime(true) + $timeout;
        $stopDeadline = null;
        while (Process::wait(false) === false) {
            $now = microtime(true);
            if ($stopping) {
                $stopDeadline ??= $now + max(1, (int)config('http-swoole.config.max_wait_time', 10) - 2);
            }
            if ($now >= $deadline || ($stopDeadline !== null && $now >= $stopDeadline)) {
                Process::kill($pid, SIGKILL);
                Process::wait(true);
                if ($now >= $deadline) {
                    self::settle($job, new MicroAppException('业务任务执行超时', MicroAppProtocol::CODE_UNAVAILABLE));
                }
                return;
            }
            usleep(20000);
        }
        MicroAppJobs::fail($job, '业务任务异常退出');
    }

    /** 子进程：执行接口并写入结果。 */
    private static function execute(array $job): void
    {
        try {
            MicroAppJobs::succeed($job, MicroAppSandbox::replay($job));
        } catch (Throwable $error) {
            self::settle($job, $error);
        }
    }

    /** 暂不可用且接口声明了重试间隔时退回队列，其余失败直接结束。 */
    private static function settle(array $job, Throwable $error): void
    {
        self::log('后台任务 ' . $job['operation'] . ' ' . $job['id'] . ' 失败：' . $error->getMessage());
        $retryAfter = null;
        if ($error instanceof MicroAppException && $error->getCode() === MicroAppProtocol::CODE_UNAVAILABLE) {
            $retryAfter = MicroAppInterfaces::background(MicroAppInterfaces::resolve($job['operation']))?->retryAfter;
        }
        if ($retryAfter !== null) {
            MicroAppJobs::defer($job, $retryAfter);
            return;
        }
        MicroAppJobs::fail($job, $error instanceof MicroAppException ? $error->getMessage() : '业务任务异常退出');
    }

    private static function log(string $message): void
    {
        echo '[' . date('Y-m-d H:i:s') . '] ' . $message . PHP_EOL;
    }
}
