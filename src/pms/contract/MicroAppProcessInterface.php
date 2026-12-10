<?php

namespace pms\contract;

/**
 * 微服务常驻任务：随 HTTP 服务启动独立进程，按间隔循环执行 tick。
 */
interface MicroAppProcessInterface
{
    /** 两次执行之间的间隔秒数。 */
    public static function interval(): int;

    /** 执行一轮任务；抛出的异常记录到输出后进入下一轮。 */
    public static function tick(): void;
}
