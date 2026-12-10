<?php

namespace pms\extend\microApp\annotate;

use Attribute;

/**
 * 仅接受 server 内部调用，网关转发的外部请求被拒绝；连接器实现接口必须声明。
 */
#[Attribute(Attribute::TARGET_CLASS)]
final class Internal
{
}
