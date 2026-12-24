<?php

namespace pms\extend\microApp;

/**
 * 已占用的工作锁，finish 后释放；未显式结束时随对象销毁释放。
 */
final class MicroAppWorkLock
{
    private bool $finished = false;

    public function __construct(public readonly string $work, public readonly string $id)
    {
    }

    public function finish(): void
    {
        if ($this->finished) {
            return;
        }
        $this->finished = true;
        MicroAppServer::call('/base/WorkLock', ['work' => $this->work, 'id' => $this->id, 'action' => 'unlock']);
    }

    public function __destruct()
    {
        $this->finish();
    }
}
