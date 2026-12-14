<?php

namespace pms\extend\microApp;

use pms\helper\microApp\MicroAppException;
use pms\helper\microApp\MicroAppProtocol;
use Swoole\Coroutine;
use Swoole\Event;
use Swoole\Server;
use Swoole\Timer;
use Throwable;

/** 每条后台请求按 delivery_id 直接启动协程。 */
final class MicroAppDispatch
{
    private const LEASE_MARGIN = 15;
    private static int $timeout;

    public static function entry(Server $server): void
    {
        $timeout = MicroAppContext::manifest()['execution_timeout_seconds'] ?? 30;
        if (!is_int($timeout) || $timeout < 0) {
            throw new MicroAppException('microApp.json 的 execution_timeout_seconds 须为非负整数');
        }
        self::$timeout = $timeout;
        MicroAppJobs::prepare();
        // 服务启动时只扫描一次。正常提交由接收请求的进程直接调度。
        $server->on('workerStart', static function (Server $server, int $id): void {
            if ($id === 0) {
                foreach (MicroAppJobs::pending() as $job) {
                    self::schedule($job['id'], $job['delay']);
                }
            }
        });
    }

    /** 先交还本次请求，再调度业务。计时器只负责指定任务的延迟执行。 */
    public static function schedule(string $id, int $delayMs = 0): void
    {
        $start = static fn() => Coroutine::create([self::class, 'run'], $id);
        if ($delayMs > 0) {
            Timer::after($delayMs, $start);
        } else {
            Event::defer($start);
        }
    }

    private static function run(string $id): void
    {
        try {
            $lease = self::$timeout === 0 ? null : self::$timeout + self::LEASE_MARGIN;
            $job = MicroAppJobs::claim($id, $lease);
            if ($job !== null) {
                self::execute($job, self::$timeout);
            }
        } catch (Throwable $error) {
            self::log('后台任务 ' . $id . ' 调度失败：' . $error->getMessage());
        }
    }

    /** 业务协程只返回执行结果，统一由调度协程记录成功、失败和超时。 */
    private static function execute(array $job, int $timeout): void
    {
        $result = null;
        $error = null;
        $run = static function () use ($job, &$result, &$error): void {
            try {
                $result = MicroAppSandbox::replay($job);
            } catch (Throwable $failure) {
                $error = $failure;
            } finally {
                if (function_exists('pdb_pool_autoclose')) {
                    pdb_pool_autoclose();
                }
            }
        };
        if ($timeout === 0) {
            // 业务自行管理执行时限，直接在本次调度协程中运行。
            $run();
        } else {
            $deadline = hrtime(true) + $timeout * 1_000_000_000;
            $cid = Coroutine::create($run);
            $remaining = ($deadline - hrtime(true)) / 1_000_000_000;
            if ($cid === false) {
                $error = new MicroAppException('业务协程启动失败');
            } elseif ($remaining <= 0 || (Coroutine::exists($cid) && !Coroutine::join([$cid], $remaining))) {
                if (Coroutine::exists($cid)) {
                    Coroutine::cancel($cid, true);
                }
                $error = new MicroAppException('业务任务执行超时', MicroAppProtocol::CODE_UNAVAILABLE);
            }
        }
        if ($error !== null) {
            self::settle($job, $error);
            return;
        }
        MicroAppJobs::succeed($job, $result);
    }

    /** 暂不可用且接口声明了重试间隔时按任务号定时重试。 */
    private static function settle(array $job, Throwable $error): void
    {
        self::log('后台任务 ' . $job['operation'] . ' ' . $job['id'] . ' 失败：' . $error->getMessage());
        $retryAfter = null;
        if ($error instanceof MicroAppException && $error->getCode() === MicroAppProtocol::CODE_UNAVAILABLE) {
            $retryAfter = MicroAppInterfaces::background(MicroAppInterfaces::resolve($job['operation']))?->retryAfter;
        }
        if ($retryAfter !== null) {
            MicroAppJobs::defer($job, $retryAfter);
            self::schedule($job['id'], $retryAfter * 1000);
            return;
        }
        MicroAppJobs::fail($job, $error instanceof MicroAppException ? $error->getMessage() : '业务任务异常退出');
    }

    private static function log(string $message): void
    {
        echo '[' . date('Y-m-d H:i:s') . '] ' . $message . PHP_EOL;
    }
}
