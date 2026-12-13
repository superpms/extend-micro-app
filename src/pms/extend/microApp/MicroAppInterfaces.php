<?php

namespace pms\extend\microApp;

use FilesystemIterator;
use pms\extend\microApp\annotate\Access;
use pms\extend\microApp\annotate\Background;
use pms\extend\microApp\annotate\Internal;
use pms\extend\microApp\annotate\Panel;
use pms\extend\microApp\annotate\TerminalOnly;
use pms\facade\Path;
use pms\helper\microApp\MicroAppException;
use pms\helper\microApp\MicroAppProtocol;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;

/**
 * 业务接口声明：路径对应的接口类、执行方式，以及从接口类导出的接口描述。
 */
final class MicroAppInterfaces
{
    private const METHODS = ['GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'HEAD'];

    /** @return class-string<MicroAppHttpApp> 接口路径对应的接口类 */
    public static function resolve(string $path): string
    {
        $route = new MicroAppHttpRoute($path);
        if (!$route->inPrefix || !is_subclass_of($route->interfaceClass, MicroAppHttpApp::class)) {
            throw new MicroAppException('接口不存在', 404);
        }
        return $route->interfaceClass;
    }

    /** 接口的后台执行声明，直接返回结果的接口为 null。 */
    public static function background(string $class): ?Background
    {
        return ((new ReflectionClass($class))->getAttributes(Background::class)[0] ?? null)?->newInstance();
    }

    /** @return list<string> 接口声明的请求方法 */
    public static function methods(ReflectionClass $class): array
    {
        $methods = (array)$class->getProperty('method')->getDefaultValue();
        if ($methods === [] || array_diff($methods, self::METHODS) !== []) {
            throw new MicroAppException('接口声明的请求方法无效：' . $class->getName(), 500);
        }
        return array_values($methods);
    }

    /** 当前服务的接口描述，内容全部来自接口类声明。 */
    public static function describe(): array
    {
        $package = config('http.structure_name.package', 'http');
        $root = Path::getApp($package);
        $interfaces = [];
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            $path = substr(str_replace('\\', '/', $file->getPathname()), strlen(rtrim($root, '/')), -4);
            $class = 'app\\' . $package . str_replace('/', '\\', $path);
            if (is_subclass_of($class, MicroAppHttpApp::class) && !(new ReflectionClass($class))->isAbstract()) {
                $interfaces[$path] = self::item($path, new ReflectionClass($class));
            }
        }
        ksort($interfaces);
        return [
            'format_version' => 1,
            'service' => MicroAppContext::name(),
            'dispatch' => [
                'authentication_header' => MicroAppProtocol::HEADER_KEY,
                'http_query_path' => MicroAppProtocol::PATH_JOB,
                'websocket_path' => MicroAppWebSocket::PATH,
            ],
            'interfaces' => array_values($interfaces),
        ];
    }

    private static function item(string $path, ReflectionClass $class): array
    {
        $must = $class->getProperty('must')->getDefaultValue();
        foreach ($must as $rule) {
            self::checkMust($class, $rule);
        }
        $background = self::background($class->getName());
        $terminalOnly = $class->getAttributes(TerminalOnly::class)[0] ?? null;
        $access = $class->getAttributes(Access::class)[0] ?? null;
        return [
            'id' => $path,
            'method' => self::methods($class),
            'path' => $path,
            'description' => self::description($class),
            'validate' => (object)$class->getProperty('validate')->getDefaultValue(),
            'must' => $must,
            'result' => (object)$class->getProperty('result')->getDefaultValue(),
            'execution' => match (true) {
                $background === null => 'inline',
                $background->retryAfter === null => 'background',
                default => ['retry_after' => $background->retryAfter],
            },
            'panel' => Panel::resolve($class),
            'internal' => $class->getAttributes(Internal::class) !== [],
            'terminals' => $terminalOnly?->newInstance()->terminals ?? [],
            'access' => $access?->newInstance()->authority ?? [],
        ];
    }

    private static function checkMust(ReflectionClass $class, array $rule): void
    {
        foreach (isset($rule['when']) ? [$rule, $rule['when']] : [$rule] as $comparison) {
            foreach (['left', 'right'] as $side) {
                $field = $comparison[$side]['field'] ?? null;
                if (!array_key_exists('value', $comparison[$side]) && (!is_string($field) || !str_starts_with($field, '/'))) {
                    throw new MicroAppException('接口 must 的字段须使用 JSON Pointer：' . $class->getName(), 500);
                }
            }
            if (!in_array($comparison['operator'], MicroAppRules::OPERATORS, true)) {
                throw new MicroAppException('接口 must 的比较方式无效：' . $class->getName(), 500);
            }
        }
    }

    /** 接口说明取类注释正文的首行。 */
    private static function description(ReflectionClass $class): string
    {
        foreach (explode("\n", (string)$class->getDocComment()) as $line) {
            $line = trim($line, " \t\r/*");
            if ($line !== '') {
                return $line;
            }
        }
        return '';
    }
}
