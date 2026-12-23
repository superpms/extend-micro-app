<?php

namespace pms\extend\microApp\middleware;

use pms\app\HttpMiddlewareApp;
use pms\extend\microApp\annotate\Internal;
use pms\extend\microApp\annotate\Panel;
use pms\extend\microApp\annotate\TerminalOnly;
use pms\extend\microApp\MicroAppContext;
use pms\helper\microApp\MicroAppException;
use pms\helper\microApp\MicroAppIdentity;
use pms\helper\microApp\MicroAppProtocol;

/**
 * 业务接口鉴权：核验接入 Key，确定所属网关，解析网关转交的身份，按接口注解校验调用方与终端。
 * 公开回调地址声明 {gatewayName} 时以地址中的网关为准，其余请求取网关请求头。
 * 接口声明 Internal 时仅接受 server 内部调用；声明 TerminalOnly 时必须携带身份。
 * 权限由 server 业务入口鉴权，微服务不比对权限；转交身份只用于区分用户数据。
 */
class MicroAppAuthMiddleware extends HttpMiddlewareApp
{
    public function entry(): void
    {
        if (!MicroAppProtocol::keyMatches(MicroAppContext::apiKey(), $this->request->header(MicroAppProtocol::HEADER_KEY))) {
            throw new MicroAppException('微服务接入 Key 核验失败', 401);
        }
        $gateway = $this->route->constructInterface()['gatewayName'] ?? $this->request->header(MicroAppProtocol::HEADER_GATEWAY);
        if ($gateway !== null) {
            MicroAppContext::useGateway($gateway);
        }
        $caller = (string)$this->request->header(MicroAppProtocol::HEADER_CALLER, '');
        $this->request->setAttach(MicroAppContext::ATTACH_CALLER, $caller);
        if ($this->class->getAttributes(Internal::class) !== [] && $caller !== MicroAppProtocol::CALLER_SERVER) {
            throw new MicroAppException('接口仅接受 server 内部调用', 403);
        }
        $header = $this->request->header(MicroAppProtocol::HEADER_IDENTITY);
        $identity = is_string($header) && $header !== '' ? MicroAppIdentity::decode($header) : null;
        $this->request->setAttach(MicroAppContext::ATTACH_IDENTITY, $identity);

        $panel = Panel::resolve($this->class);
        if ($panel !== null && ($caller !== MicroAppProtocol::CALLER_GATEWAY || $identity === null)) {
            throw new MicroAppException('管理面板需要网关转交身份', 403);
        }
        if ($caller === MicroAppProtocol::CALLER_GATEWAY
            && $this->request->header('X-Micro-App-Panel', '') !== ($panel ?? '')) {
            throw new MicroAppException('管理面板与接口声明不符', 403);
        }

        $terminalOnly = $this->class->getAttributes(TerminalOnly::class)[0] ?? null;
        if ($terminalOnly === null) {
            return;
        }
        if ($identity === null) {
            throw new MicroAppException('未登录', 401);
        }
        if (!in_array($identity->terminal, $terminalOnly->newInstance()->terminals, true)) {
            throw new MicroAppException('终端验证失败: 当前终端[' . $identity->terminal . '] 不在允许列表中', 403);
        }
    }
}
