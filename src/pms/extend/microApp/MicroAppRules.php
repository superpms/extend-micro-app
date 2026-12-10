<?php

namespace pms\extend\microApp;

use pms\helper\microApp\MicroAppException;

/**
 * 接口声明规则：$validate 参数校验、$must 跨字段校验、$result 返回结果校验。
 */
final class MicroAppRules
{
    /** must 支持的比较方式。 */
    public const OPERATORS = ['equal', 'not_equal', 'less', 'less_or_equal', 'greater', 'greater_or_equal'];

    /**
     * 按 $validate 规则校验并转换一组参数。type 支持 string、enum、int、float、bool、array、
     * package（以 package 子规则校验对象）及可调用的校验函数（返回 true 为有效）。
     *
     * @param array<string, array> $rules 参数规则
     * @param callable(string): mixed $read 读取参数值
     * @return array<string, mixed>
     */
    public static function validate(array $rules, callable $read): array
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
                    ? self::validate($rule['package'] ?? [], static fn(string $key) => $value[$key] ?? null)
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

    /**
     * 对校验后的参数执行跨字段规则，不成立时以规则的 message 失败。
     *
     * @param list<array{left: array, operator: string, right: array, message: string, when?: array}> $rules
     * 操作数为 {field: JSON Pointer} 与 {value: 固定值} 二者之一；when 为适用条件，不成立时跳过该规则
     */
    public static function must(array $rules, array $input): void
    {
        foreach ($rules as $rule) {
            if (isset($rule['when']) && !self::compare($rule['when'], $input)) {
                continue;
            }
            if (!self::compare($rule, $input)) {
                throw new MicroAppBusinessException($rule['message']);
            }
        }
    }

    /**
     * 严格校验返回结果，不做类型转换。type 支持 string、enum、int、float、bool、array、package、any；
     * package 子字段声明 required 时必须存在，字段为 null 视为缺失。
     */
    public static function result(array $rule, mixed $value): bool
    {
        $valid = match ($rule['type'] ?? 'any') {
            'string', 'enum' => is_string($value),
            'int', 'integer' => is_int($value),
            'float', 'number' => is_int($value) || is_float($value),
            'bool', 'boolean' => is_bool($value),
            'array' => is_array($value),
            'package' => is_array($value) && (!$value || !array_is_list($value)),
            'any' => true,
            default => throw new MicroAppException('返回结果声明的类型无效：' . json_encode($rule['type']), 500),
        };
        $allowed = $rule['in'] ?? $rule['enum'] ?? null;
        if (!$valid || (is_array($allowed) && !in_array($value, $allowed, true))) {
            return false;
        }
        foreach ($rule['package'] ?? [] as $name => $field) {
            $item = $value[$name] ?? null;
            if ($item === null ? !empty($field['required']) : !self::result($field, $item)) {
                return false;
            }
        }
        return true;
    }

    /** 比较两个操作数；字段不存在、类型不可比较大小时不成立。 */
    private static function compare(array $rule, array $input): bool
    {
        if (!self::read($rule['left'], $input, $left) || !self::read($rule['right'], $input, $right)) {
            return false;
        }
        $order = match (true) {
            (is_int($left) || is_float($left)) && (is_int($right) || is_float($right)) => $left <=> $right,
            is_string($left) && is_string($right) => strcmp($left, $right),
            default => null,
        };
        $equal = $order === null ? $left === $right : $order === 0;
        return match ($rule['operator']) {
            'equal' => $equal,
            'not_equal' => !$equal,
            'less' => $order !== null && $order < 0,
            'less_or_equal' => $order !== null && $order <= 0,
            'greater' => $order !== null && $order > 0,
            'greater_or_equal' => $order !== null && $order >= 0,
        };
    }

    /** 读取操作数的值，字段不存在时返回 false。 */
    private static function read(array $operand, array $input, mixed &$value): bool
    {
        if (array_key_exists('value', $operand)) {
            $value = $operand['value'];
            return true;
        }
        $value = $input;
        foreach (explode('/', substr($operand['field'], 1)) as $segment) {
            $segment = str_replace(['~1', '~0'], ['/', '~'], $segment);
            if (!is_array($value) || !array_key_exists($segment, $value)) {
                return false;
            }
            $value = $value[$segment];
        }
        return true;
    }
}
