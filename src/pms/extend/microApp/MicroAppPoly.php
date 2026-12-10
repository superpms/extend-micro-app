<?php

namespace pms\extend\microApp;

use ArrayAccess;
use Countable;
use IteratorAggregate;
use JsonSerializable;
use Traversable;
use ArrayIterator;

/**
 * server 结构参数的读取视图：属性与下标读取，缺失字段为 null，数组字段继续包装。
 */
final class MicroAppPoly implements ArrayAccess, Countable, IteratorAggregate, JsonSerializable
{
    public function __construct(private array $data = [])
    {
    }

    public function __get(string $name): mixed
    {
        return $this->wrap($this->data[$name] ?? null);
    }

    public function __isset(string $name): bool
    {
        return isset($this->data[$name]);
    }

    public function offsetExists(mixed $offset): bool
    {
        return isset($this->data[$offset]);
    }

    public function offsetGet(mixed $offset): mixed
    {
        return $this->wrap($this->data[$offset] ?? null);
    }

    public function offsetSet(mixed $offset, mixed $value): void
    {
        throw new \LogicException('server 结构参数只读');
    }

    public function offsetUnset(mixed $offset): void
    {
        throw new \LogicException('server 结构参数只读');
    }

    public function count(): int
    {
        return count($this->data);
    }

    public function getIterator(): Traversable
    {
        return new ArrayIterator(array_map([$this, 'wrap'], $this->data));
    }

    public function toArray(): array
    {
        return $this->data;
    }

    public function jsonSerialize(): array
    {
        return $this->data;
    }

    private function wrap(mixed $value): mixed
    {
        return is_array($value) ? new self($value) : $value;
    }
}
