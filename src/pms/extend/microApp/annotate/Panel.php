<?php

namespace pms\extend\microApp\annotate;

use Attribute;
use InvalidArgumentException;
use ReflectionClass;

/** 接口所属管理面板。子类继承最近一级声明，用户身份终端另由 TerminalOnly 限定。 */
#[Attribute(Attribute::TARGET_CLASS)]
final class Panel
{
    public function __construct(public readonly string $name)
    {
        if (!in_array($name, ['manage', 'customer'], true)) {
            throw new InvalidArgumentException('无效的微服务面板 ' . $name);
        }
    }

    /** 解析接口和父类声明，普通业务接口返回 null。 */
    public static function resolve(ReflectionClass $class): ?string
    {
        do {
            $attribute = $class->getAttributes(self::class)[0] ?? null;
            if ($attribute !== null) {
                return $attribute->newInstance()->name;
            }
        } while ($class = $class->getParentClass());
        return null;
    }
}
