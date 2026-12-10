<?php

namespace pms\extend\microApp;

use pms\helper\microApp\MicroAppException;
use pms\helper\microApp\MicroAppProtocol;
use Swoole\Coroutine;
use Swoole\Coroutine\Channel;
use Swoole\Coroutine\Http\Server as HttpServer;
use Swoole\Http\Request;
use Swoole\Http\Response;
use Swoole\Process;
use Swoole\Server;
use Swoole\WebSocket\CloseFrame;
use Swoole\WebSocket\Frame;
use Throwable;

/**
 * WebSocket 入口：按 microApp.json 的 websocket 在独立地址监听 /ws，以接入 Key 握手。
 * 请求 {type: call, id, operation, input} 调用接口，{type: query, id, delivery_id} 查询后台任务；
 * 回包保留请求的 id，其余字段同 HTTP 统一响应。
 */
final class MicroAppWebSocket
{
    public const PATH = '/ws';

    public static function entry(Server $server): void
    {
        if (!isset(MicroAppContext::manifest()['websocket'])) {
            return;
        }
        $listen = MicroAppContext::listen('websocket');
        $server->addProcess(new Process(static function () use ($listen): void {
            $http = new HttpServer($listen['host'], $listen['port'], false, true);
            $http->set(['package_max_length' => 8 * 1024 * 1024]);
            $http->handle('/', static function (Request $request, Response $response): void {
                self::reject($response, 404, '接口不存在');
            });
            $http->handle(self::PATH, static function (Request $request, Response $response): void {
                self::accept($request, $response);
            });
            if (!$http->start()) {
                throw new MicroAppException('WebSocket 监听失败：' . $http->errMsg);
            }
        }, false, 0, true));
    }

    private static function accept(Request $request, Response $response): void
    {
        if (!MicroAppProtocol::keyMatches(MicroAppContext::apiKey(), $request->header[strtolower(MicroAppProtocol::HEADER_KEY)] ?? null)) {
            self::reject($response, 401, '微服务接入 Key 核验失败');
            return;
        }
        if (!$response->upgrade()) {
            return;
        }
        while (true) {
            $frame = $response->recv();
            if (!$frame instanceof Frame || $frame instanceof CloseFrame) {
                break;
            }
            // 每次调用使用独立协程，接口的请求上下文互不影响。
            $replies = new Channel(1);
            Coroutine::create(static function () use ($request, $frame, $replies): void {
                $replies->push(self::reply($request->header, $frame));
            });
            if (!$response->push($replies->pop())) {
                break;
            }
        }
        $response->close();
    }

    /** @param array<string, string> $headers 握手请求头 */
    private static function reply(array $headers, Frame $frame): string
    {
        $id = null;
        try {
            $message = $frame->opcode === WEBSOCKET_OPCODE_TEXT ? json_decode($frame->data, true) : null;
            if (!is_array($message) || !is_string($message['id'] ?? null)) {
                throw new MicroAppException('WebSocket 请求格式错误', 400);
            }
            $id = $message['id'];
            $data = match ($message['type'] ?? null) {
                'call' => is_string($message['operation'] ?? null) && is_array($message['input'] ?? null)
                    ? MicroAppSandbox::call($message['operation'], $headers, $message['input'])
                    : throw new MicroAppException('WebSocket 请求格式错误', 400),
                'query' => MicroAppJobs::query((string)($message['delivery_id'] ?? '')),
                default => throw new MicroAppException('WebSocket 请求格式错误', 400),
            };
            return self::encode(['id' => $id, 'code' => 200, 'data' => $data, 'message' => 'success']);
        } catch (MicroAppException $error) {
            return self::encode(['id' => $id, 'code' => $error->getCode() ?: 500, 'data' => null, 'message' => $error->getMessage(), 'error' => $error->error]);
        } catch (Throwable $error) {
            echo '[' . date('Y-m-d H:i:s') . '] WebSocket 调用失败：' . $error . PHP_EOL;
            return self::encode(['id' => $id, 'code' => 500, 'data' => null, 'message' => '系统内部错误']);
        }
    }

    private static function reject(Response $response, int $status, string $message): void
    {
        $response->status($status);
        $response->header('Content-Type', 'application/json; charset=utf-8');
        $response->end(self::encode(['code' => $status, 'data' => null, 'message' => $message]));
    }

    private static function encode(array $value): string
    {
        return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
