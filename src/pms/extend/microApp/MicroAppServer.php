<?php

namespace pms\extend\microApp;

use pms\helper\fetch\Envelope;
use pms\helper\microApp\MicroAppIdentity;
use pms\helper\microApp\MicroAppProtocol;

/**
 * 回调当前网关的宿主接口：POST {url}/{gateway}{api}，提交自身名称与该网关的 api_key。
 */
final class MicroAppServer
{
    /** 构造回调当前网关的请求信封。 */
    public static function envelope(string $api, array $input = [], ?MicroAppIdentity $identity = null, int $timeout = 30): Envelope
    {
        $gateway = MicroAppContext::gatewayConfig();
        $base = $gateway['url'] . '/' . $gateway['gateway'];
        return MicroAppProtocol::envelope($base, $gateway['api_key'], MicroAppContext::name(), 'POST', $api, $input, $identity, $timeout);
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
}
