<?php

namespace pms\extend\microApp;

use pms\helper\microApp\MicroAppProtocol;
use pms\inject\HttpRequestInject;
use pms\interpreter\http\sandbox\HttpRequest;

/**
 * 由请求方法、接口路径、请求头与参数构造的接口请求，用于后台任务与 WebSocket 调用。
 */
final class MicroAppRequest extends HttpRequest
{
    /** 随任务保存的请求头：调用方、网关、身份与对外地址。 */
    private const CONTEXT_HEADERS = [
        MicroAppProtocol::HEADER_CALLER,
        MicroAppProtocol::HEADER_GATEWAY,
        MicroAppProtocol::HEADER_IDENTITY,
        MicroAppProtocol::HEADER_FORWARDED_PROTO,
        MicroAppProtocol::HEADER_FORWARDED_HOST,
        MicroAppProtocol::HEADER_FORWARDED_PREFIX,
        MicroAppProtocol::HEADER_FORWARDED_FOR,
    ];

    /** @return array<string, string> 请求中需要随任务保存的请求头 */
    public static function contextHeaders(HttpRequestInject $request): array
    {
        $headers = [];
        foreach (self::CONTEXT_HEADERS as $name) {
            $value = $request->header($name);
            if (is_string($value) && $value !== '') {
                $headers[strtolower($name)] = $value;
            }
        }
        return $headers;
    }

    /** 构造参数依次为请求方法、接口路径、请求头与业务参数。 */
    protected function platformConstruct(...$args): void
    {
        [$method, $path, $headers, $this->post] = $args;
        $this->server = ['request_method' => $method, 'request_uri' => $path];
        $this->header = array_change_key_case($headers);
        $this->input = json_encode($this->post, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $this->inputLoaded = true;
    }

    /** 请求内容在构造时已确定。 */
    protected function platformInit(): void
    {
    }
}
