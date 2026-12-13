<?php

namespace pms\extend\microApp\annotate;

use Attribute;

/**
 * 接口所需权限声明，随接口描述同步到 server；权限由 server 业务入口鉴权，微服务不比对。
 */
#[Attribute(Attribute::TARGET_CLASS)]
final class Access
{
    /** @var list<string> */
    public readonly array $authority;

    public function __construct(string $authority, string ...$authorities)
    {
        $this->authority = [$authority, ...$authorities];
    }
}
