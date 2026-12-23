<?php

namespace pms\extend\microApp;

use pms\facade\Ctx;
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

    /** 当前协程上下文中的网关名称键。 */
    private const CTX_GATEWAY = 'micro_app_gateway';

    private static ?array $manifest = null;

    /** 当前微服务名称。 */
    public static function name(): string
    {
        return self::manifest()['name'];
    }

    /** 当前微服务接入 Key。 */
    public static function apiKey(): string
    {
        return self::manifest()['api_key'];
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

    /** @return list<string> microApp.json 的 gateways 中配置的全部网关名称 */
    public static function gateways(): array
    {
        return array_keys(self::manifest()['gateways']);
    }

    /** 指定当前协程所属网关，其后的回调、对外地址与网关数据均归属该网关。 */
    public static function useGateway(string $name): void
    {
        Ctx::set(self::CTX_GATEWAY, $name);
    }

    /** 当前网关名称，来自网关请求头、公开回调地址的 {gatewayName}、后台任务保存的请求头。 */
    public static function gateway(): string
    {
        return Ctx::get(self::CTX_GATEWAY) ?? throw new MicroAppException('当前请求未携带网关名称', 400);
    }

    /**
     * 当前网关的连接配置。
     *
     * @return array{url: string, api_key: string, prefix: string, gateway: string}
     */
    public static function gatewayConfig(): array
    {
        $name = self::gateway();
        return self::manifest()['gateways'][$name] ?? throw new MicroAppException('microApp.json 未配置网关：' . $name, 404);
    }

    /** 经当前网关访问本服务的路径前缀：/{prefix}/{vendor}-{package}。 */
    public static function gatewayPath(): string
    {
        return '/' . self::gatewayConfig()['prefix'] . '/' . str_replace('/', '-', self::name());
    }

    /**
     * 本服务路径对外的完整地址：取当前网关转交的协议、域名，路径挂在网关前缀下。
     *
     * @param string $path 本服务路径，以 / 开头
     */
    public static function publicUrl(HttpRequestInject $request, string $path): string
    {
        $host = $request->header(MicroAppProtocol::HEADER_FORWARDED_HOST)
            ?? throw new MicroAppException('当前请求未携带对外域名，无法生成对外地址');
        return $request->header(MicroAppProtocol::HEADER_FORWARDED_PROTO) . '://' . $host . self::gatewayPath() . $path;
    }

    /** 读取宿主根目录的 microApp.json。 */
    public static function manifest(): array
    {
        return self::$manifest ??= json_decode(file_get_contents(Path::getRoot('microApp.json')), true, 512, JSON_THROW_ON_ERROR);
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
        return json_decode(file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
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
