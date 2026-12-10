<?php

namespace pms\extend\microApp\annotate;

use Attribute;
use pms\helper\microApp\MicroAppException;

/**
 * 后台接口：请求通过鉴权与参数校验后存入任务库，立即返回 {status: accepted, delivery_id}，由任务进程执行。
 * 声明 retryAfter 时，以 MicroAppProtocol::CODE_UNAVAILABLE 失败、执行超时的任务间隔指定秒数后重试，直到成功。
 */
#[Attribute(Attribute::TARGET_CLASS)]
final class Background
{
    /** @param int|null $retryAfter 重试间隔秒数，null 为失败即结束 */
    public function __construct(public readonly ?int $retryAfter = null)
    {
        if ($retryAfter !== null && $retryAfter <= 0) {
            throw new MicroAppException('后台接口的重试间隔须为正整数', 500);
        }
    }
}
