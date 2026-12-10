<?php

namespace pms\extend\microApp;

use pms\annotate\Inject;
use pms\app\HttpApp;
use pms\helper\microApp\MicroAppException;
use pms\helper\microApp\MicroAppIdentity;
use pms\helper\microApp\MicroAppProtocol;
use pms\inject\HttpRequestInject;

/**
 * 微服务业务接口基类：统一响应 {code, data, message}、网关身份读取与接口声明。
 * $validate 规则：type（string、int、float、bool、array、enum、package、any）、required、default、min、max、maxlength、enum、in、package、desc；
 * 校验通过的参数经 safe() 读取。声明 Background 注解的接口在任务进程执行。
 */
abstract class MicroAppHttpApp extends HttpApp
{
    #[Inject(HttpRequestInject::class)]
    protected HttpRequestInject $request;

    /** @var string|list<string> 接受的请求方法 */
    protected string|array $method = 'POST';

    /** @var array<string, array> 请求参数校验规则 */
    protected array $validate = [];

    /** @var list<array> 参数跨字段规则，格式见 MicroAppRules::must() */
    protected array $must = [];

    /** @var array 返回结果规则，校验 success() 的 data，格式见 MicroAppRules::result() */
    protected array $result = [];

    private ?array $safeParams = null;

    /** 网关转交的用户身份，内部调用与免登录接口为 null。 */
    protected function identity(): ?MicroAppIdentity
    {
        return MicroAppContext::identity($this->request);
    }

    /** 网关转交的用户身份，缺失时抛出未登录。 */
    protected function requireIdentity(): MicroAppIdentity
    {
        return MicroAppContext::requireIdentity($this->request);
    }

    /** 当前登录用户 UUID，缺少身份时抛出未登录。 */
    protected function userUUID(): string
    {
        return (string)$this->requireIdentity()->userinfo['uuid'];
    }

    /** 当前登录主体类型。 */
    protected function userTenantType(): string
    {
        return $this->requireIdentity()->tenantType;
    }

    /** 当前登录主体 UUID。 */
    protected function userTenantUUID(): string
    {
        return $this->requireIdentity()->tenantUuid;
    }

    /** 读取按 $validate 校验后的参数，未声明的参数不可读取；$key 为 null 时返回全部。 */
    protected function safe(?string $key = null, mixed $default = null): mixed
    {
        $this->safeParams ??= $this->validated();
        return $key === null ? $this->safeParams : ($this->safeParams[$key] ?? $default);
    }

    /** @return array<string, mixed> 按 $validate 校验并转换、满足 $must 的参数 */
    private function validated(): array
    {
        $safe = MicroAppRules::validate($this->validate, fn(string $name) => $this->request->params($name));
        MicroAppRules::must($this->must, $safe);
        return $safe;
    }

    /** 后台接口接收请求时校验参数，返回值随任务保存。 */
    final public function acceptParams(): array
    {
        return $this->safe();
    }

    /** 任务进程恢复接收时已校验的参数。 */
    final public function restoreParams(array $safe): void
    {
        $this->safeParams = $safe;
    }

    /** 当前后台任务号，重试与重新领取时保持不变，可用于外部操作去重；直接执行的接口为 null。 */
    protected function deliveryId(): ?string
    {
        return $this->request->getAttach(MicroAppContext::ATTACH_DELIVERY);
    }

    /** 原样输出响应体。 */
    protected function back(mixed $data): mixed
    {
        return $this->resRaw = $data;
    }

    /** 仅含提示信息的成功响应。 */
    protected function successMessage(string $message): array
    {
        return $this->resRaw = ['code' => 200, 'data' => null, 'message' => $message];
    }

    /** 业务失败响应，默认 code 300。 */
    protected function error(string $message, int $code = 300, array $other = []): array
    {
        return $this->resRaw = ['code' => $code, 'data' => null, 'message' => $message, ...$other];
    }

    /** 请求参数：query、表单与 JSON 请求体合并。 */
    protected function input(): array
    {
        return $this->request->params();
    }

    /** 请求来源 IP：经网关转交时取网关登记的 X-Forwarded-For，直接调用时取连接地址。 */
    protected function clientIp(): string
    {
        if (MicroAppContext::caller($this->request) === MicroAppProtocol::CALLER_GATEWAY) {
            return trim((string)$this->request->header(MicroAppProtocol::HEADER_FORWARDED_FOR, ''));
        }
        return trim($this->request->ip());
    }

    /** 读取原始请求参数，$key 为 null 时返回全部。 */
    protected function params(?string $key = null, mixed $default = null): mixed
    {
        return $this->request->params($key, $default);
    }

    /** 读取单个请求参数。 */
    protected function param(string $name, mixed $default = null): mixed
    {
        return $this->request->params($name, $default);
    }

    /**
     * 校验必填参数（null 与空字符串视为缺失），缺失时抛出业务失败。
     * @param array<string, string> $fields 参数名 => 中文说明
     */
    protected function required(array $fields): void
    {
        foreach ($fields as $name => $desc) {
            $value = $this->request->params($name);
            if ($value === null || $value === '') {
                throw new MicroAppBusinessException($desc . '不能为空');
            }
        }
    }

    /** 宿主连接器、广播转交的位置参数。 */
    protected function args(): array
    {
        return $this->input()['args'];
    }

    /** 成功响应，$other 为附加的顶层字段（如 total）。 */
    protected function success(mixed $data, array $other = []): array
    {
        if ($this->result !== [] && !MicroAppRules::result($this->result, $data)) {
            throw new MicroAppException('接口结果不符合声明的返回结构', 500);
        }
        return $this->resRaw = ['code' => 200, 'data' => $data, 'message' => 'success', ...$other];
    }
}
