<?php

namespace pms\extend\microApp;

use pms\facade\Ctx;
use pms\helper\microApp\MicroAppException;
use pms\helper\microApp\MicroAppIdentity;
use pms\helper\microApp\MicroAppProtocol;
use pms\inject\HttpRequestInject;
use pms\interpreter\http\Sandbox;
use pms\interpreter\http\sandbox\HttpResponse;
use ReflectionClass;

/**
 * 微服务接口执行：鉴权后按接口声明校验请求方法，后台接口存入任务库并返回接收回执，其余接口直接执行。
 */
final class MicroAppSandbox extends Sandbox
{
    /**
     * 任务协程执行已保存的任务并恢复所属网关，鉴权与参数校验在接收时已完成。
     *
     * @param array{id: string, operation: string, input: array, headers: array} $job
     */
    public static function replay(array $job): mixed
    {
        $class = MicroAppInterfaces::resolve($job['operation']);
        try {
            $sandbox = self::open($class, $job['operation'], $job['headers'], $job['input']);
            $gateway = $sandbox->request->header(MicroAppProtocol::HEADER_GATEWAY);
            if ($gateway !== null) {
                MicroAppContext::useGateway($gateway);
            }
            $identity = $sandbox->request->header(MicroAppProtocol::HEADER_IDENTITY);
            $sandbox->request->setAttach(MicroAppContext::ATTACH_IDENTITY, $identity === null ? null : MicroAppIdentity::decode($identity));
            $sandbox->request->setAttach(MicroAppContext::ATTACH_CALLER, (string)$sandbox->request->header(MicroAppProtocol::HEADER_CALLER, ''));
            $sandbox->request->setAttach(MicroAppContext::ATTACH_DELIVERY, $job['id']);
            $interface = $sandbox->create($class);
            $interface->restoreParams($job['input']);
            return $sandbox->result($interface);
        } finally {
            restore_error_handler();
        }
    }

    /**
     * WebSocket 按接口路径调用，鉴权、参数校验与执行方式同 HTTP。
     *
     * @param array<string, string> $headers 握手请求头
     */
    public static function call(string $operation, array $headers, array $input): mixed
    {
        $class = MicroAppInterfaces::resolve($operation);
        $sandbox = self::open($class, $operation, $headers, $input);
        $sandbox->middleware(new ReflectionClass($class));
        $interface = $sandbox->create($class);
        return MicroAppInterfaces::background($class) === null
            ? $sandbox->result($interface)
            : $sandbox->accept($interface);
    }

    protected function middleware(ReflectionClass $interfaceClass): void
    {
        parent::middleware($interfaceClass);
        if (!in_array($this->request->method(), MicroAppInterfaces::methods($interfaceClass), true)) {
            throw new MicroAppException('请求方法错误', 405);
        }
    }

    protected function execute()
    {
        $class = $this->route->interfaceClass;
        if (!is_subclass_of($class, MicroAppHttpApp::class) || MicroAppInterfaces::background($class) === null) {
            return parent::execute();
        }
        $this->initInterpreterConfig();
        $this->middleware(new ReflectionClass($class));
        $receipt = $this->accept($this->create($class));
        $this->response->header('Content-Type', $this->contentType);
        $this->response->end($this->contentToString(['code' => 200, 'data' => $receipt, 'message' => 'success'], $this->contentType));
        return $receipt;
    }

    /** 以给定请求内容建立执行环境。 */
    private static function open(string $class, string $operation, array $headers, array $input): self
    {
        set_error_handler('HttpCustomErrorHandler');
        $method = MicroAppInterfaces::methods(new ReflectionClass($class))[0];
        $sandbox = new self(new MicroAppRequest($method, $operation, $headers, $input), new HttpResponse());
        $sandbox->route = new MicroAppHttpRoute($operation);
        $sandbox->request->init();
        Ctx::set(HttpRequestInject::class, $sandbox->request);
        $sandbox->route->activate($sandbox->request, $sandbox->response);
        $sandbox->putInject();
        $sandbox->initInterpreterConfig();
        return $sandbox;
    }

    private function create(string $class): MicroAppHttpApp
    {
        /** @var MicroAppHttpApp $interface */
        $interface = $this->invokeClass($this->getClass($class));
        $interface->app = $this->route->app;
        $interface->terminal = $this->route->terminal;
        return $interface;
    }

    /** 校验参数后存入任务库，返回接收回执。 */
    private function accept(MicroAppHttpApp $interface): array
    {
        $operation = '/' . str_replace('\\', '/', $this->route->interface);
        return MicroAppJobs::submit($operation, $interface->acceptParams(), MicroAppRequest::contextHeaders($this->request));
    }

    /** 执行接口并返回统一响应的 data，业务失败以异常返回。 */
    private function result(MicroAppHttpApp $interface): mixed
    {
        $interface->__prepare();
        $response = $interface->entry() ?? (new ReflectionClass($interface))->getProperty('resRaw')->getValue($interface);
        $interface->__teardown();
        if (!is_array($response) || !isset($response['code'])) {
            throw new MicroAppException('接口未返回统一响应', 500);
        }
        if ($response['code'] !== 200) {
            throw new MicroAppException((string)($response['message'] ?? ''), (int)$response['code'], $response['error'] ?? null);
        }
        return $response['data'] ?? null;
    }
}
