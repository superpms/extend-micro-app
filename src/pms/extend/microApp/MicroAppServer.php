<?php

namespace pms\extend\microApp;

use pms\helper\fetch\Envelope;
use pms\helper\microApp\MicroAppException;
use pms\helper\microApp\MicroAppIdentity;
use pms\helper\microApp\MicroAppProtocol;
use Swoole\Coroutine;
use Throwable;

/**
 * 主动请求当前网关的宿主接口：POST {gateway.url}{api}。出口为 server、网关路由器时请求相同。
 */
final class MicroAppServer
{
    /** 构造请求当前网关的信封。 */
    public static function envelope(string $api, array $input = [], ?MicroAppIdentity $identity = null, int $timeout = 30): Envelope
    {
        $outlet = MicroAppContext::outlet();
        $gateway = MicroAppContext::gateway();
        // 出口为 server 时只服务于该网关，其他网关的请求不得送达。
        if (isset($outlet['name']) && $outlet['name'] !== $gateway) {
            throw new MicroAppException('本服务未接入网关：' . $gateway, 404);
        }
        $envelope = MicroAppProtocol::envelope($outlet['url'], $outlet['api_key'], MicroAppContext::name(), 'POST', $api, $input, $identity, $timeout, $gateway);
        return $envelope->with(['request' => [
            'headers' => [...$envelope->request['headers'], MicroAppProtocol::HEADER_TIMEOUT => [(string)$timeout]],
        ]]);
    }

    /**
     * 调用当前网关的宿主接口并返回统一响应的 data。
     *
     * @param string $api 宿主网关接口路径，以 / 开头，如 /identity/UserRead
     * @param array $input 业务参数
     * @param MicroAppIdentity|null $identity 转交的用户身份
     * @param int $timeout 整体超时秒数，0 为永不超时
     * @return mixed
     */
    public static function call(string $api, array $input = [], ?MicroAppIdentity $identity = null, int $timeout = 30): mixed
    {
        return MicroAppProtocol::send(self::envelope($api, $input, $identity, $timeout), MicroAppProtocol::CALLER_SERVER);
    }

    /** 在独立协程中请求当前网关的宿主接口，不等待结果，失败时记录日志。参数同 call，服务须启用 SWOOLE_HOOK_NATIVE_CURL。 */
    public static function notify(string $api, array $input = [], ?MicroAppIdentity $identity = null, int $timeout = 30): void
    {
        $envelope = self::envelope($api, $input, $identity, $timeout);
        Coroutine::create(static function () use ($envelope, $api): void {
            try {
                MicroAppProtocol::send($envelope, MicroAppProtocol::CALLER_SERVER);
            } catch (Throwable $error) {
                echo '[' . date('Y-m-d H:i:s') . '] 通知 ' . $api . ' 失败：' . $error->getMessage() . PHP_EOL;
            }
        });
    }

    /** 从网关路由器读取本服务接入的网关。 */
    public static function gateways(): array
    {
        $outlet = MicroAppContext::outlet();
        return MicroAppProtocol::send(
            MicroAppProtocol::envelope($outlet['url'], $outlet['api_key'], MicroAppContext::name(), 'GET', '/List'),
            '网关路由器',
        );
    }
}
