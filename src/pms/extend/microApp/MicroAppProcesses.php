<?php

namespace pms\extend\microApp;

use pms\contract\MicroAppProcessInterface;
use pms\helper\microApp\MicroAppException;
use Swoole\Coroutine;
use Swoole\Process;
use Swoole\Server;
use Throwable;

/**
 * 按 microApp.json 的 processes 为每个常驻任务挂载独立进程，逐网关执行。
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
                    foreach (self::gateways() as $gateway) {
                        // 每个网关使用独立协程，上下文中的网关与平台配置互不影响。
                        Coroutine::join([Coroutine::create(static fn() => self::tick($class, $gateway))]);
                    }
                    Coroutine::sleep(max(1, $class::interval()));
                }
            }, false, 0, true));
        }
    }

    /** @return list<string> 在线的网关名称 */
    private static function gateways(): array
    {
        try {
            return array_keys(array_filter(MicroAppContext::gateways(), static fn(array $gateway) => $gateway['online']));
        } catch (Throwable $error) {
            echo '[' . date('Y-m-d H:i:s') . '] 读取网关列表失败：' . $error->getMessage() . PHP_EOL;
            return [];
        }
    }

    private static function tick(string $class, string $gateway): void
    {
        MicroAppContext::useGateway($gateway);
        try {
            $class::tick();
        } catch (Throwable $error) {
            echo '[' . date('Y-m-d H:i:s') . '] ' . $class . ' 执行失败（网关 ' . $gateway . '）：' . $error->getMessage() . PHP_EOL;
        } finally {
            if (function_exists('pdb_pool_autoclose')) {
                pdb_pool_autoclose();
            }
        }
    }
}
