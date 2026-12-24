<?php

namespace pms\extend\microApp;

/**
 * 持有 server 工作锁执行业务，与 server 内同名工作互斥；锁在等待占锁时长内获取，业务结束后释放。
 */
final class MicroAppWork
{
    /** 获取锁的请求超时（秒），覆盖 server 侧等待占锁的最长时长。 */
    private const LOCK_TIMEOUT = 330;

    /**
     * @param string $work server 登记的工作类型，如 user_auth_account
     * @param string $id 工作唯一标识
     */
    public static function run(string $work, string $id, callable $fn): mixed
    {
        MicroAppServer::call('/base/WorkLock', ['work' => $work, 'id' => $id, 'action' => 'lock'], null, self::LOCK_TIMEOUT);
        try {
            return $fn();
        } finally {
            MicroAppServer::call('/base/WorkLock', ['work' => $work, 'id' => $id, 'action' => 'unlock']);
        }
    }

    /**
     * 占用本服务私有的工作锁，返回的锁须在工作结束时 finish。
     *
     * @param string $id 工作唯一标识，server 按调用方服务隔离
     * @param int $seconds 占锁时长（秒），上限 600
     */
    public static function start(string $id, int $seconds = 60): MicroAppWorkLock
    {
        MicroAppServer::call('/base/WorkLock', ['work' => 'app', 'id' => $id, 'seconds' => $seconds, 'action' => 'lock'], null, self::LOCK_TIMEOUT);
        return new MicroAppWorkLock('app', $id);
    }

    /**
     * 占用 server 登记的工作锁并持有到 finish，用于覆盖多步操作的场景。
     *
     * @param string $work server 登记的工作类型，如 user_auth_identity
     * @param string $id 工作唯一标识
     */
    public static function hold(string $work, string $id): MicroAppWorkLock
    {
        MicroAppServer::call('/base/WorkLock', ['work' => $work, 'id' => $id, 'action' => 'lock'], null, self::LOCK_TIMEOUT);
        return new MicroAppWorkLock($work, $id);
    }
}
