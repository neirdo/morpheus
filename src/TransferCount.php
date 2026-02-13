<?php

namespace Morpheus;

use Illuminate\Contracts\Support\Arrayable;
use JsonSerializable;

/**
 * @phpstan-type CountArray array{moved: int, merged: int, handled: int}
 *
 * @implements Arrayable<string, int>
 */
final readonly class TransferCount implements Arrayable, JsonSerializable
{
    public function __construct(
        public int $moved = 0,
        public int $merged = 0,
        public int $handled = 0,
    ) {}

    public function total(): int
    {
        return $this->moved + $this->merged + $this->handled;
    }

    public function isEmpty(): bool
    {
        return $this->total() === 0;
    }

    /**
     * @return CountArray
     */
    public function toArray(): array
    {
        return ['moved' => $this->moved, 'merged' => $this->merged, 'handled' => $this->handled];
    }

    /**
     * @return CountArray
     */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
