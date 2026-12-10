<?php

namespace pms\extend\microApp;

use pms\annotate\Inject;
use pms\app\HttpApp;
use pms\helper\microApp\MicroAppIdentity;
use pms\helper\microApp\MicroAppProtocol;
use pms\inject\HttpRequestInject;

/**
 * 微服务业务接口基类：统一响应 {code, data, message}、网关身份读取与请求参数校验。
 * $validate 规则：type（string、int、float、bool、array、enum、any）、required、default、min、max、maxlength、enum、in、desc；
 * 校验通过的参数经 safe() 读取。
 */
abstract class MicroAppHttpApp extends HttpApp
{
    #[Inject(HttpRequestInject::class)]
    protected HttpRequestInject $request;

    /** @var array<string, array> 请求参数校验规则 */
    protected array $validate = [];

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

    /** @return array<string, mixed> 按 $validate 校验并转换后的参数 */
    private function validated(): array
    {
        return self::validateRules($this->validate, fn(string $name) => $this->request->params($name));
    }

    /**
     * 按规则校验一组参数。type 支持 string、enum、int、float、bool、array、package（以 package 子规则校验对象）
     * 及可调用的校验函数（返回 true 为有效）。
     *
     * @param array<string, array> $rules 参数规则
     * @param callable(string): mixed $read 读取参数值
     * @return array<string, mixed>
     */
    private static function validateRules(array $rules, callable $read): array
    {
        $safe = [];
        foreach ($rules as $name => $rule) {
            $desc = (string)($rule['desc'] ?? $name);
            $value = $read($name);
            if ($value === null || $value === '') {
                if (!empty($rule['required'])) {
                    throw new MicroAppBusinessException($desc . '不能为空');
                }
                if (array_key_exists('default', $rule)) {
                    $safe[$name] = $rule['default'];
                }
                continue;
            }
            $type = $rule['type'] ?? 'any';
            if (is_callable($type)) {
                if ($type($value) !== true) {
                    throw new MicroAppBusinessException($desc . '无效');
                }
                $safe[$name] = $value;
                continue;
            }
            $value = match ($type) {
                'string', 'enum' => is_scalar($value) ? (string)$value : throw new MicroAppBusinessException($desc . '须为字符串'),
                'int', 'integer' => is_numeric($value) && (string)(int)$value === (string)$value || is_int($value) ? (int)$value : throw new MicroAppBusinessException($desc . '须为整数'),
                'float', 'number' => is_numeric($value) ? (float)$value : throw new MicroAppBusinessException($desc . '须为数字'),
                'bool', 'boolean' => filter_var($value, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE) ?? throw new MicroAppBusinessException($desc . '须为布尔值'),
                'array' => is_array($value) ? $value : throw new MicroAppBusinessException($desc . '须为数组'),
                'package' => is_array($value) && (!$value || !array_is_list($value))
                    ? self::validateRules($rule['package'] ?? [], static fn(string $key) => $value[$key] ?? null)
                    : throw new MicroAppBusinessException($desc . '须为对象'),
                default => $value,
            };
            $allowed = $rule['in'] ?? $rule['enum'] ?? null;
            if (is_array($allowed) && !in_array($value, $allowed, true)) {
                throw new MicroAppBusinessException($desc . '取值无效');
            }
            $size = match (true) {
                is_int($value), is_float($value) => $value,
                is_string($value) => mb_strlen($value),
                is_array($value) && $type !== 'package' => count($value),
                default => null,
            };
            if ($size !== null && ((isset($rule['min']) && $size < $rule['min']) || (isset($rule['max']) && $size > $rule['max']))) {
                throw new MicroAppBusinessException($desc . '超出允许范围');
            }
            if (isset($rule['maxlength']) && is_string($value) && mb_strlen($value) > $rule['maxlength']) {
                throw new MicroAppBusinessException($desc . '长度超出限制');
            }
            $safe[$name] = $value;
        }
        return $safe;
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
        return $this->resRaw = ['code' => 200, 'data' => $data, 'message' => 'success', ...$other];
    }
}
