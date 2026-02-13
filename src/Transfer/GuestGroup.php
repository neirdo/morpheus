<?php

namespace Morpheus\Transfer;

use Illuminate\Contracts\Database\Query\Expression;
use Illuminate\Database\Grammar;

/** @internal */
final readonly class GuestGroup implements Expression
{
    /** @param list<string> $columns */
    public function __construct(private array $columns) {}

    public function getValue(Grammar $grammar): string
    {
        $columns = array_map(fn (string $column) => $grammar->wrap('morpheus_guest.'.$column), $this->columns);

        return 'dense_rank() over (order by '.implode(', ', $columns).') as guest_group';
    }
}
