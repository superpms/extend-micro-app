<?php

namespace pms\extend\microApp;

use pms\contract\HttpEntrypointInterface;
use pms\facade\Path;
use pms\helper\microApp\MicroAppException;
use pms\helper\microApp\MicroAppProtocol;
use pms\inject\HttpRequestInject;
use pms\inject\HttpResponseInject;
use Swoole\Event;
use Swoole\Server;
use Throwable;

/**
 * 微服务标准接口，重启仅接受宿主内部调用。
 */
final class MicroAppInfoEntrypoint implements HttpEntrypointInterface
{
    private static ?Server $server = null;

    /** 绑定当前服务实例，重启时仅关闭本服务。 */
    public static function bindServer(Server $server): void
    {
        self::$server = $server;
    }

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
                case MicroAppProtocol::PATH_RESTART:
                    if ($request->header(MicroAppProtocol::HEADER_CALLER) !== MicroAppProtocol::CALLER_SERVER) {
                        throw new MicroAppException('接口仅接受 server 内部调用', 403);
                    }
                    if ($request->method() !== 'POST') {
                        throw new MicroAppException('重启接口仅接受 POST', 405);
                    }
                    if (self::$server === null) {
                        throw new MicroAppException('当前服务未绑定 Swoole 实例', 503);
                    }
                    self::success($response, ['status' => 'accepted']);
                    Event::defer(static function (): void {
                        if (!self::$server->shutdown()) {
                            error_log('微服务重启失败，Swoole 关闭信号发送失败');
                        }
                    });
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
        $entry = $manifest['admin_assets']['entry'] ?? null;
        if (is_string($entry) && preg_match('~^resource/admin/(?:[a-zA-Z0-9_-]+/)*[a-zA-Z0-9_-]+(?:[.][a-zA-Z0-9_-]+)*[.]vue$~D', $entry)) {
            $declared[] = $entry;
        }
        foreach ($manifest['admin_assets']['files'] ?? [] as $source) {
            if (is_string($source) && preg_match('~^resource/admin/(?:[a-zA-Z0-9_-]+/)*[a-zA-Z0-9_-]+(?:[.][a-zA-Z0-9_-]+)*[.](vue|js|css)$~D', $source)) {
                $declared[] = $source;
            }
        }
        foreach (['manage', 'customer'] as $group) {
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
        $types = ['vue' => 'text/plain; charset=utf-8', 'js' => 'application/javascript', 'css' => 'text/css', 'json' => 'application/json', 'svg' => 'image/svg+xml'];
        $response->header('Content-Type', $types[strtolower(pathinfo($path, PATHINFO_EXTENSION))] ?? (mime_content_type($path) ?: 'application/octet-stream'));
        $response->sendfile($path);
    }

    private static function success(HttpResponseInject $response, mixed $data): void
    {
        $response->header('Content-Type', 'application/json; charset=utf-8');
        $response->end(json_encode(['code' => 200, 'data' => $data, 'message' => 'success'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }
}
