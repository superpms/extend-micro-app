<?php

namespace pms\extend\microApp;

use pms\contract\HttpEntrypointInterface;
use pms\facade\Path;
use pms\helper\microApp\MicroAppProtocol;
use pms\inject\HttpRequestInject;
use pms\inject\HttpResponseInject;
use pms\interpreter\http\sandbox\HttpRoute;

/**
 * 微服务业务路由：挂载根路径，/{A}/{B}/{C} 定位接口类 app\http\A\B\C。
 * 终端由网关身份决定，接口以 TerminalOnly 注解限定终端。
 */
class MicroAppHttpRoute extends HttpRoute implements HttpEntrypointInterface
{
    /** 路由层终端名，用户终端读取 MicroAppContext::identity()。 */
    public const TERMINAL = 'microApp';

    private array $routeParams = [];

    public static function prefixes(): array
    {
        return ['/'];
    }

    /** 接口按声明的请求方法与执行方式执行。 */
    public static function handle(HttpRequestInject $request, HttpResponseInject $response): void
    {
        (new MicroAppSandbox($request, $response))->run();
    }

    public function __construct(string $pathinfo, ?string $forward = null)
    {
        parent::__construct($pathinfo, $forward);
        $this->inStatic = false;
        $this->isStm = true;
        $this->app = str_replace('/', '-', MicroAppContext::name());
        $this->terminal = self::TERMINAL;
        $this->inApp = true;
        $this->inTerminal = true;
        $route = MicroAppProtocol::publicRoute(MicroAppContext::manifest()['public'] ?? [], $pathinfo);
        $this->routeParams = $route['params'] ?? [];
        $this->inPrefix = preg_match('#^/([A-Za-z][A-Za-z0-9_]*(?:/[A-Za-z][A-Za-z0-9_]*)*)/?$#D', $route['path'] ?? $pathinfo, $parts) === 1;
        if (!$this->inPrefix) {
            return;
        }
        $this->interface = str_replace('/', '\\', $parts[1]);
        $this->pathinfo = $pathinfo;
        $this->interfaceClass = $forward ?? 'app\\' . config('http.structure_name.package', 'http') . '\\' . $this->interface;
    }

    public function constructInterface(): array
    {
        return $this->routeParams;
    }

    /** @return list<string> HTTP 全局配置目录 */
    public function configPaths(): array
    {
        return [Path::getConfig('interpreter', config('http.app.structure.package', 'http'))];
    }

    public function exceptionClass()
    {
        return MicroAppExceptionHandle::class;
    }
}
