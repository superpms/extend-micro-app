<?php

namespace pms\extend\microApp\annotate;

use Attribute;

/**
 * 接口所需权限：身份生效权限含 * 、含任一声明值即通过。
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
