<?php

namespace pms\extend\microApp;

/**
 * 本服务私有的短期缓存，经 server 宿主网关接口 /cache/Store 存取，值以 JSON 保存。
 */
final class MicroAppCache
{
    /** 写入缓存，$ttl 为有效秒数（上限 86400）。 */
    public static function set(string $key, mixed $value, int $ttl): bool
    {
        return MicroAppServer::call('/cache/Store', ['action' => 'set', 'key' => $key, 'value' => $value, 'ttl' => $ttl]);
    }

    /** 读取缓存，不存在、已过期时为 null。 */
    public static function get(string $key): mixed
    {
        return MicroAppServer::call('/cache/Store', ['action' => 'get', 'key' => $key]);
    }

    public static function delete(string $key): bool
    {
        return MicroAppServer::call('/cache/Store', ['action' => 'delete', 'key' => $key]);
    }
}
