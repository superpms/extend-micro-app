<?php

namespace pms\extend\microApp;

use pms\contract\LifecycleInterface;
use pms\hook\HttpEntrypointHook;
use pms\hook\HttpLifecycleHook;

/**
 * 启动时挂载业务路由、标准信息接口，以及随 HTTP 服务启动的常驻进程、后台任务协程与 WebSocket 入口。
 */
class Setup implements LifecycleInterface
{
    public static function entry(string $rootPath): void
    {
        if (class_exists(HttpEntrypointHook::class)) {
            HttpEntrypointHook::mount(MicroAppHttpRoute::class);
            HttpEntrypointHook::mount(MicroAppInfoEntrypoint::class);
        }
        if (class_exists(HttpLifecycleHook::class)) {
            HttpLifecycleHook::mount(LIFECYCLE_SERVER_BOOTED, [MicroAppInfoEntrypoint::class, 'bindServer']);
            HttpLifecycleHook::mount(LIFECYCLE_SERVER_BOOTED, [MicroAppProcesses::class, 'entry']);
            HttpLifecycleHook::mount(LIFECYCLE_SERVER_BOOTED, [MicroAppDispatch::class, 'entry']);
            HttpLifecycleHook::mount(LIFECYCLE_SERVER_BOOTED, [MicroAppWebSocket::class, 'entry']);
        }
    }
}
