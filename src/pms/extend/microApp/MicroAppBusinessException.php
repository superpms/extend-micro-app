<?php

namespace pms\extend\microApp;

use pms\helper\microApp\MicroAppException;

/**
 * 微服务业务失败，默认 code 300，与 server 业务异常一致；error 为供 server 识别的机器标识。
 */
class MicroAppBusinessException extends MicroAppException
{
    public function __construct(string $message = '', int $code = 300, ?string $error = null)
    {
        parent::__construct($message, $code, $error);
    }
}
