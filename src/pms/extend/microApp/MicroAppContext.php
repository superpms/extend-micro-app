<?php

namespace pms\extend\microApp;

use JsonException;
use pms\facade\Path;
use pms\helper\microApp\MicroAppException;
use pms\helper\microApp\MicroAppIdentity;
use pms\helper\microApp\MicroAppProtocol;
use pms\inject\HttpRequestInject;

/**
 * 当前微服务的启动配置、声明与请求身份，配置与声明同在宿主根目录的 microApp.json。
 */
final class MicroAppContext
{
    /** 请求附加数据中的身份键。 */
    public const ATTACH_IDENTITY = 'micro_app_identity';

    /** 请求附加数据中的调用方键。 */
    public const ATTACH_CALLER = 'micro_app_caller';

    /** 请求附加数据中的后台任务号键。 */
    public const ATTACH_DELIVERY = 'micro_app_delivery';

    private static ?array $manifest = null;

    /** 当前微服务名称。 */
    public static function name(): string
    {
        return self::manifest()['name'];
    }

    /** 当前微服务接入 Key。 */
    public static function apiKey(): string
    {
        return (string)(self::manifest()['api_key'] ?? '');
    }

    /**
     * 监听地址，microApp.json 中格式为 "IP:端口"。
     *
     * @param string $protocol http、websocket
     * @return array{host: string, port: int}
     */
    public static function listen(string $protocol): array
    {
        $address = self::manifest()[$protocol] ?? null;
        if (!is_string($address) || !preg_match('/^(?:\[([0-9a-fA-F:.]+)]|([0-9.]+)):(\d{1,5})$/', $address, $match)) {
            throw new MicroAppException('microApp.json 的 ' . $protocol . ' 须为 "IP:端口"');
        }
        return ['host' => $match[1] !== '' ? $match[1] : $match[2], 'port' => (int)$match[3]];
    }

    /** server 网关的挂载前缀。 */
    public static function serverPrefix(): string
    {
        return trim((string)(self::manifest()['server']['prefix'] ?? 'microApp'), '/');
    }

    /** server 宿主网关的挂载前缀，本服务回调 server 的接口挂载其下。 */
    public static function serverGateway(): string
    {
        return trim((string)self::manifest()['server']['gateway'], '/');
    }

    /** 经网关访问本服务的路径前缀：/{server.prefix}/{vendor}-{package}。 */
    public static function gatewayPath(): string
    {
        return '/' . self::serverPrefix() . '/' . str_replace('/', '-', self::name());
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

    /** 读取宿主根目录的 microApp.json。 */
    public static function manifest(): array
    {
        if (self::$manifest !== null) {
            return self::$manifest;
        }
        $path = Path::getRoot('microApp.json');
        $content = is_file($path) ? file_get_contents($path) : false;
        if ($content === false) {
            throw new MicroAppException('微服务配置文件不存在：' . $path);
        }
        $manifest = json_decode($content, true, 512, JSON_THROW_ON_ERROR);
        if (!is_string($manifest['name'] ?? null) || $manifest['name'] === '') {
            throw new MicroAppException('microApp.json 缺少 name');
        }
        return self::$manifest = $manifest;
    }

    /** 与 microApp.json 同一部署根目录下的私有配置目录。 */
    public static function deploymentConfigDir(): string
    {
        return Path::getRoot('deploy/config');
    }

    /** 读取项目内的私有部署连接配置，不将其写入服务声明。 */
    public static function deploymentConnections(): array
    {
        $path = path_join(self::deploymentConfigDir(), 'connections.json');
        $content = is_readable($path) ? file_get_contents($path) : false;
        if ($content === false) {
            throw new MicroAppException('未配置微服务部署连接文件');
        }
        try {
            $connections = json_decode($content, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new MicroAppException('微服务部署连接文件格式无效');
        }
        if (!is_array($connections)) {
            throw new MicroAppException('微服务部署连接文件格式无效');
        }
        return $connections;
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
