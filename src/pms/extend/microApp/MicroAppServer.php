<?php

namespace pms\extend\microApp;

use pms\helper\fetch\Envelope;
use pms\helper\microApp\MicroAppIdentity;
use pms\helper\microApp\MicroAppProtocol;

/**
 * 回调 server 内部接口：POST {server.url}/{prefix}/.server{api}，以自身名称与接入 Key 核验。
 */
final class MicroAppServer
{
    /** 构造回调 server 的请求信封。 */
    public static function envelope(string $api, array $input = [], ?MicroAppIdentity $identity = null, int $timeout = 30): Envelope
    {
        $base = rtrim((string)config('micro-app.server.url'), '/') . '/' . trim((string)config('micro-app.server.prefix', 'microApp'), '/') . '/.server';
        return MicroAppProtocol::envelope($base, MicroAppContext::apiKey(), MicroAppContext::name(), 'POST', $api, $input, $identity, $timeout);
    }

    /**
     * 调用 server 内部接口并返回统一响应的 data。
     *
     * @param string $api 内部接口路径，以 / 开头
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
