<?php

namespace pms\extend\microApp;

use pms\contract\HttpEntrypointInterface;
use pms\contract\MicroAppBroadcastInterface;
use pms\facade\Path;
use pms\helper\microApp\MicroAppException;
use pms\helper\microApp\MicroAppProtocol;
use pms\inject\HttpRequestInject;
use pms\inject\HttpResponseInject;
use Throwable;

/**
 * 标准信息接口 /.micro-app/{manifest|health|broadcast|asset|config-file|describe|job}，仅接受持有接入 Key 的调用。
 */
final class MicroAppInfoEntrypoint implements HttpEntrypointInterface
{
    public static function prefixes(): array
    {
        return ['/.micro-app'];
    }

    public static function handle(HttpRequestInject $request, HttpResponseInject $response): void
    {
        $request->init();
        try {
            if (!MicroAppProtocol::keyMatches(MicroAppContext::apiKey(), $request->header(MicroAppProtocol::HEADER_KEY))) {
                throw new MicroAppException('微服务接入 Key 核验失败', 401);
            }
            switch ($request->pathinfo()) {
                case MicroAppProtocol::PATH_MANIFEST:
                    self::success($response, MicroAppContext::manifest());
                    return;
                case MicroAppProtocol::PATH_HEALTH:
                    $manifest = MicroAppContext::manifest();
                    self::success($response, ['status' => 'ok', 'name' => $manifest['name'], 'version' => $manifest['version'] ?? '']);
                    return;
                case MicroAppProtocol::PATH_BROADCAST:
                    self::success($response, self::broadcast($request));
                    return;
                case MicroAppProtocol::PATH_ASSET:
                    self::asset((string)$request->get('file', ''), $response);
                    return;
                case MicroAppProtocol::PATH_CONFIG_FILE:
                    self::success($response, self::configFile($request));
                    return;
                case MicroAppProtocol::PATH_DESCRIBE:
                    self::success($response, MicroAppInterfaces::describe());
                    return;
                case MicroAppProtocol::PATH_JOB:
                    self::success($response, MicroAppJobs::query((string)($request->params('delivery_id') ?? '')));
                    return;
            }
            throw new MicroAppException('标准信息接口不存在', 404);
        } catch (Throwable $e) {
            $code = $e->getCode() ?: 500;
            $response->status($code >= 400 && $code < 600 ? $code : 500);
            $response->header('Content-Type', 'application/json; charset=utf-8');
            $response->end(json_encode(['code' => $e->getCode() ?: 500, 'data' => null, 'message' => $e->getMessage()], JSON_UNESCAPED_UNICODE));
        }
    }

    /** 按 broadcasts 项的 handler 分发声明订阅的宿主广播，事件名为 {hook}:{lifecycle}。 */
    private static function broadcast(HttpRequestInject $request): mixed
    {
        $input = json_decode((string)$request->rawContent(), true, 512, JSON_THROW_ON_ERROR);
        $event = $input['event'] ?? null;
        $handlers = [];
        foreach (MicroAppContext::manifest()['broadcasts'] ?? [] as $item) {
            $handlers[$item['hook'] . ':' . $item['lifecycle']] = $item['handler'] ?? null;
        }
        if (!is_string($event) || !array_key_exists($event, $handlers)) {
            throw new MicroAppException('未订阅的广播事件：' . (is_string($event) ? $event : ''), 400);
        }
        $handler = $handlers[$event];
        if (!is_string($handler) || !is_subclass_of($handler, MicroAppBroadcastInterface::class)) {
            throw new MicroAppException('广播事件未配置处理类：' . $event, 500);
        }
        return $handler::handle($input['args']);
    }

    /**
     * 管理端配置文件 manage.cfg_file：GET 读取，POST 以请求体中已有键覆盖并保存。支持 php、json。
     */
    private static function configFile(HttpRequestInject $request): array
    {
        $file = MicroAppContext::manifest()['manage']['cfg_file'] ?? null;
        if (!is_string($file) || $file === '') {
            throw new MicroAppException('未声明管理端配置文件', 404);
        }
        $path = Path::getRoot(ltrim($file, '/'));
        $extension = pathinfo($path, PATHINFO_EXTENSION);
        $data = match ($extension) {
            'php' => load_php_config($path),
            'json' => load_json_config($path),
            default => throw new MicroAppException('管理端配置文件仅支持 php、json', 500),
        };
        if ($request->method() !== 'POST') {
            return $data;
        }
        $input = json_decode((string)$request->rawContent(), true, 512, JSON_THROW_ON_ERROR);
        foreach ($input as $key => $value) {
            if (array_key_exists($key, $data)) {
                $data[$key] = $value;
            }
        }
        $saved = $extension === 'php' ? save_php_config($path, $data) : save_json_config($path, $data);
        if ($saved === false) {
            throw new MicroAppException('管理端配置文件保存失败', 500);
        }
        return $data;
    }

    /** 输出声明中登记的文件：icon、admin_assets、manage、customer；管理端配置文件 cfg_file 仅经 config-file 接口读写。 */
    private static function asset(string $file, HttpResponseInject $response): void
    {
        $manifest = MicroAppContext::manifest();
        $declared = [$manifest['icon'] ?? null];
        foreach (['admin_assets', 'manage', 'customer'] as $group) {
            foreach ($manifest[$group] ?? [] as $key => $path) {
                if ($key !== 'cfg_file') {
                    $declared[] = $path;
                }
            }
        }
        $file = '/' . ltrim($file, '/');
        if (!in_array($file, array_map(static fn($path) => is_string($path) ? '/' . ltrim($path, '/') : null, $declared), true)) {
            throw new MicroAppException('资源未在服务声明中登记：' . $file, 404);
        }
        $path = Path::getRoot(ltrim($file, '/'));
        if (!is_file($path)) {
            throw new MicroAppException('资源文件不存在：' . $file, 404);
        }
        $types = ['js' => 'application/javascript', 'css' => 'text/css', 'json' => 'application/json', 'svg' => 'image/svg+xml'];
        $response->header('Content-Type', $types[strtolower(pathinfo($path, PATHINFO_EXTENSION))] ?? (mime_content_type($path) ?: 'application/octet-stream'));
        $response->sendfile($path);
    }

    private static function success(HttpResponseInject $response, mixed $data): void
    {
        $response->header('Content-Type', 'application/json; charset=utf-8');
        $response->end(json_encode(['code' => 200, 'data' => $data, 'message' => 'success'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }
}
