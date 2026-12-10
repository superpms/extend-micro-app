<?php

namespace pms\extend\microApp\annotate;

use Attribute;

/**
 * 仅允许身份终端为指定值的请求。
 */
#[Attribute(Attribute::TARGET_CLASS)]
final class TerminalOnly
{
    /** @var list<string> */
    public readonly array $terminals;

    public function __construct(string $terminal, string ...$terminals)
    {
        $this->terminals = [$terminal, ...$terminals];
    }
}
