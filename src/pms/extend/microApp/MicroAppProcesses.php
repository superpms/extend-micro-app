<?php

namespace pms\extend\microApp;

use pms\contract\MicroAppProcessInterface;
use pms\helper\microApp\MicroAppException;
use Swoole\Coroutine;
use Swoole\Process;
use Swoole\Server;
use Throwable;

/**
 * 按 microApp.json 的 processes 为每个常驻任务挂载独立进程。
 */
final class MicroAppProcesses
{
    public static function entry(Server $server): void
    {
        foreach (MicroAppContext::manifest()['processes'] ?? [] as $class) {
            if (!is_string($class) || !is_subclass_of($class, MicroAppProcessInterface::class)) {
                throw new MicroAppException('常驻任务须实现 MicroAppProcessInterface：' . json_encode($class));
            }
            $server->addProcess(new Process(static function () use ($class): void {
                while (true) {
                    try {
                        $class::tick();
                    } catch (Throwable $error) {
                        echo '[' . date('Y-m-d H:i:s') . '] ' . $class . ' 执行失败：' . $error->getMessage() . PHP_EOL;
                    } finally {
                        if (function_exists('pdb_pool_autoclose')) {
                            pdb_pool_autoclose();
                        }
                    }
                    Coroutine::sleep(max(1, $class::interval()));
                }
            }, false, 0, true));
        }
    }
}
