<?php

namespace pms\extend\microApp;

use PDO;
use pms\facade\Path;
use pms\helper\microApp\MicroAppException;
use Swoole\Atomic;

/**
 * 后台任务库 runtime/micro-app/jobs.sqlite：接收、领取、结束、延迟重试与查询。
 * 领取写入租约，执行进程异常退出后租约到期的任务可再次领取；结果仅由当前租约持有者写入。
 * 连接按次打开，SQLite 连接不跨进程使用。
 */
final class MicroAppJobs
{
    private static ?Atomic $signal = null;

    /** 服务启动前建库，并创建各进程共享的新任务信号。 */
    public static function prepare(): void
    {
        $directory = self::directory();
        if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new MicroAppException('后台任务目录创建失败：' . $directory, 500);
        }
        $db = self::db();
        $db->exec('PRAGMA journal_mode = WAL');
        $db->exec("CREATE TABLE IF NOT EXISTS jobs (
            id TEXT PRIMARY KEY NOT NULL,
            operation TEXT NOT NULL,
            input TEXT NOT NULL,
            headers TEXT NOT NULL,
            status TEXT NOT NULL CHECK (status IN ('queued', 'running', 'succeeded', 'failed')),
            created_at INTEGER NOT NULL,
            lease_id TEXT,
            lease_until INTEGER,
            result TEXT,
            error TEXT
        )");
        $db->exec('CREATE INDEX IF NOT EXISTS jobs_due ON jobs (status, lease_until, created_at)');
        self::$signal = new Atomic();
    }

    /**
     * 保存任务并返回接收回执。
     *
     * @param string $operation 接口路径
     * @param array $input 已校验的参数
     * @param array<string, string> $headers 调用方、身份与对外地址请求头
     * @return array{status: string, delivery_id: string}
     */
    public static function submit(string $operation, array $input, array $headers): array
    {
        if (self::$signal === null) {
            throw new MicroAppException('后台接口需要在 microApp.json 声明 workers', 500);
        }
        $id = self::uuid();
        self::db()->prepare("INSERT INTO jobs (id, operation, input, headers, status, created_at) VALUES (?, ?, ?, ?, 'queued', ?)")
            ->execute([$id, $operation, self::encode($input), self::encode($headers), self::now()]);
        self::wake();
        return ['status' => 'accepted', 'delivery_id' => $id];
    }

    /**
     * 领取一个到期任务，租约秒数须覆盖执行超时。
     *
     * @return array{id: string, operation: string, input: array, headers: array, lease_id: string}|null
     */
    public static function claim(int $lease): ?array
    {
        $now = self::now();
        $leaseId = self::uuid();
        $statement = self::db()->prepare("UPDATE jobs SET status = 'running', lease_id = ?, lease_until = ?
            WHERE rowid = (
                SELECT rowid FROM jobs
                WHERE (status = 'queued' AND lease_until IS NULL)
                   OR (status IN ('queued', 'running') AND lease_until <= ?)
                ORDER BY created_at, rowid LIMIT 1
            )
            RETURNING id, operation, input, headers, lease_id");
        $statement->bindValue(1, $leaseId);
        $statement->bindValue(2, $now + $lease * 1000, PDO::PARAM_INT);
        $statement->bindValue(3, $now, PDO::PARAM_INT);
        $statement->execute();
        $job = $statement->fetchAll()[0] ?? null;
        if ($job === null) {
            return null;
        }
        $job['input'] = json_decode($job['input'], true, 512, JSON_THROW_ON_ERROR);
        $job['headers'] = json_decode($job['headers'], true, 512, JSON_THROW_ON_ERROR);
        return $job;
    }

    /** 保存成功结果，租约已失效时不写入。 */
    public static function succeed(array $job, mixed $result): void
    {
        self::finish($job, 'succeeded', self::encode($result), null);
    }

    /** 保存失败信息，租约已失效时不写入。 */
    public static function fail(array $job, string $error): void
    {
        self::finish($job, 'failed', null, $error);
    }

    /** 退回队列，指定秒数后再次领取。 */
    public static function defer(array $job, int $seconds): void
    {
        $statement = self::db()->prepare("UPDATE jobs SET status = 'queued', lease_id = NULL, lease_until = ? WHERE id = ? AND lease_id = ?");
        $statement->bindValue(1, self::now() + $seconds * 1000, PDO::PARAM_INT);
        $statement->bindValue(2, $job['id']);
        $statement->bindValue(3, $job['lease_id']);
        $statement->execute();
    }

    /**
     * 按任务号查询：status 为 queued、running、succeeded（含 result）、failed（含 error）。
     *
     * @return array{delivery_id: string, operation: string, status: string, result?: mixed, error?: string}
     */
    public static function query(string $id): array
    {
        if (preg_match('/^[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}$/D', $id) !== 1) {
            throw new MicroAppException('任务号格式错误', 400);
        }
        if (self::$signal === null) {
            throw new MicroAppException('任务不存在', 404);
        }
        $statement = self::db()->prepare('SELECT operation, status, result, error FROM jobs WHERE id = ?');
        $statement->execute([$id]);
        $job = $statement->fetchAll()[0] ?? null;
        if ($job === null) {
            throw new MicroAppException('任务不存在', 404);
        }
        $data = ['delivery_id' => $id, 'operation' => $job['operation'], 'status' => $job['status']];
        return match ($job['status']) {
            'succeeded' => [...$data, 'result' => json_decode($job['result'], true, 512, JSON_THROW_ON_ERROR)],
            'failed' => [...$data, 'error' => $job['error']],
            default => $data,
        };
    }

    /** 等待新任务信号，超过指定秒数返回，用于领取到期的重试任务。 */
    public static function wait(float $seconds): void
    {
        self::$signal->wait($seconds);
    }

    /** 唤醒一个等待中的任务进程。 */
    public static function wake(): void
    {
        self::$signal->wakeup();
    }

    /** 结束后清除参数与身份，仅保留结果。 */
    private static function finish(array $job, string $status, ?string $result, ?string $error): void
    {
        self::db()->prepare("UPDATE jobs SET status = ?, result = ?, error = ?, input = '{}', headers = '{}',
            lease_id = NULL, lease_until = NULL WHERE id = ? AND lease_id = ?")
            ->execute([$status, $result, $error, $job['id'], $job['lease_id']]);
    }

    private static function db(): PDO
    {
        $db = new PDO('sqlite:' . self::directory() . '/jobs.sqlite', null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_TIMEOUT => 5,
        ]);
        $db->exec('PRAGMA synchronous = FULL');
        return $db;
    }

    private static function directory(): string
    {
        return Path::getRuntime('/micro-app');
    }

    private static function encode(mixed $value): string
    {
        return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
    }

    private static function now(): int
    {
        return (int)(microtime(true) * 1000);
    }

    private static function uuid(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr(ord($bytes[6]) & 0x0f | 0x40);
        $bytes[8] = chr(ord($bytes[8]) & 0x3f | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }
}
