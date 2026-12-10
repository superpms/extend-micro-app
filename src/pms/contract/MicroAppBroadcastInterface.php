<?php

namespace pms\contract;

/**
 * 微服务广播处理：接收 server 转交的宿主广播位置参数，返回值作为统一响应的 data。
 */
interface MicroAppBroadcastInterface
{
    public static function handle(array $args): mixed;
}
