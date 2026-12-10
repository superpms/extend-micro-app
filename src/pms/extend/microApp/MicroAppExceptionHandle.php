<?php

namespace pms\extend\microApp;

use Closure;
use pms\helper\microApp\MicroAppException;
use pms\HttpExceptionHandle;
use Throwable;

/**
 * 微服务异常响应：MicroAppException 以其 code、message 与机器标识 error 输出统一响应。
 */
class MicroAppExceptionHandle extends HttpExceptionHandle
{
    protected function autoHandle(Throwable $exception, Closure $statusCode)
    {
        if ($exception instanceof MicroAppException) {
            $this->setHandleCode($exception::class, $exception->getCode() ?: 500,
                $exception->error === null ? null : static fn() => ['error' => $exception->error]);
        }
    }
}
