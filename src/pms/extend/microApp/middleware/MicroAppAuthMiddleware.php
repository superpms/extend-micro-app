<?php

namespace pms\extend\microApp\middleware;

use pms\app\HttpMiddlewareApp;
use pms\extend\microApp\annotate\Access;
use pms\extend\microApp\annotate\Internal;
use pms\extend\microApp\annotate\TerminalOnly;
use pms\extend\microApp\MicroAppContext;
use pms\helper\microApp\MicroAppException;
use pms\helper\microApp\MicroAppIdentity;
use pms\helper\microApp\MicroAppProtocol;

/**
 * 业务接口鉴权：核验接入 Key，解析网关转交的身份，按接口注解校验调用方、终端与权限。
 * 接口声明 Internal 时仅接受 server 内部调用；声明 TerminalOnly、Access 时必须携带身份。
 */
class MicroAppAuthMiddleware extends HttpMiddlewareApp
{
    public function entry(): void
    {
        if (!MicroAppProtocol::keyMatches(MicroAppContext::apiKey(), $this->request->header(MicroAppProtocol::HEADER_KEY))) {
            throw new MicroAppException('微服务接入 Key 核验失败', 401);
        }
        $caller = (string)$this->request->header(MicroAppProtocol::HEADER_CALLER, '');
        $this->request->setAttach(MicroAppContext::ATTACH_CALLER, $caller);
        if ($this->class->getAttributes(Internal::class) !== [] && $caller !== MicroAppProtocol::CALLER_SERVER) {
            throw new MicroAppException('接口仅接受 server 内部调用', 403);
        }
        $header = $this->request->header(MicroAppProtocol::HEADER_IDENTITY);
        $identity = is_string($header) && $header !== '' ? MicroAppIdentity::decode($header) : null;
        $this->request->setAttach(MicroAppContext::ATTACH_IDENTITY, $identity);

        $terminalOnly = $this->class->getAttributes(TerminalOnly::class)[0] ?? null;
        $access = $this->class->getAttributes(Access::class)[0] ?? null;
        if ($terminalOnly === null && $access === null) {
            return;
        }
        if ($identity === null) {
            throw new MicroAppException('未登录', 401);
        }
        if ($terminalOnly !== null && !in_array($identity->terminal, $terminalOnly->newInstance()->terminals, true)) {
            throw new MicroAppException('终端验证失败: 当前终端[' . $identity->terminal . '] 不在允许列表中', 403);
        }
        if ($access !== null && !in_array('*', $identity->authority, true)
            && array_intersect($access->newInstance()->authority, $identity->authority) === []) {
            throw new MicroAppException('无访问权限', 403);
        }
    }
}
