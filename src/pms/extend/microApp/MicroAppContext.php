<?php

namespace pms\extend\microApp;

use pms\facade\Path;
use pms\helper\microApp\MicroAppException;
use pms\helper\microApp\MicroAppIdentity;
use pms\helper\microApp\MicroAppProtocol;
use pms\inject\HttpRequestInject;

/**
 * 当前微服务的配置、声明与请求身份。
 */
final class MicroAppContext
{
    /** 请求附加数据中的身份键。 */
    public const ATTACH_IDENTITY = 'micro_app_identity';

    /** 请求附加数据中的调用方键。 */
    public const ATTACH_CALLER = 'micro_app_caller';

    private static ?array $manifest = null;

    /** 当前微服务名称。 */
    public static function name(): string
    {
        return (string)config('micro-app.name');
    }

    /** 当前微服务接入 Key。 */
    public static function apiKey(): string
    {
        return (string)config('micro-app.api_key');
    }

    /** 经网关访问本服务的路径前缀：/{server.prefix}/{vendor}-{package}。 */
    public static function gatewayPath(): string
    {
        return '/' . trim((string)config('micro-app.server.prefix'), '/') . '/' . str_replace('/', '-', self::name());
    }

    /**
     * 本服务路径对外的完整地址：取网关或 server 转交的协议、域名，路径挂在网关前缀下。
     *
     * @param string $path 本服务路径，以 / 开头
     */
    public static function publicUrl(HttpRequestInject $request, string $path): string
    {
        $host = trim((string)$request->header(MicroAppProtocol::HEADER_FORWARDED_HOST, ''));
        if ($host === '') {
            throw new MicroAppException('当前请求未携带对外域名，无法生成对外地址');
        }
        $proto = trim((string)$request->header(MicroAppProtocol::HEADER_FORWARDED_PROTO, '')) ?: 'https';
        return $proto . '://' . $host . self::gatewayPath() . $path;
    }

    /** 读取宿主根目录的服务声明 microApp.json。 */
    public static function manifest(): array
    {
        if (self::$manifest !== null) {
            return self::$manifest;
        }
        $path = Path::getRoot('microApp.json');
        $content = is_file($path) ? file_get_contents($path) : false;
        if ($content === false) {
            throw new MicroAppException('服务声明文件不存在：' . $path);
        }
        $manifest = json_decode($content, true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($manifest) || ($manifest['name'] ?? null) !== self::name()) {
            throw new MicroAppException('服务声明 name 须与配置 micro-app.name 一致');
        }
        return self::$manifest = $manifest;
    }

    /** 网关转交的用户身份，内部调用与免登录接口为 null。 */
    public static function identity(HttpRequestInject $request): ?MicroAppIdentity
    {
        return $request->getAttach(self::ATTACH_IDENTITY);
    }

    /** 网关转交的用户身份，缺失时抛出未登录。 */
    public static function requireIdentity(HttpRequestInject $request): MicroAppIdentity
    {
        return self::identity($request) ?? throw new MicroAppException('未登录', 401);
    }

    /** 调用方名称：server 为宿主。 */
    public static function caller(HttpRequestInject $request): string
    {
        return (string)$request->getAttach(self::ATTACH_CALLER, '');
    }
}
