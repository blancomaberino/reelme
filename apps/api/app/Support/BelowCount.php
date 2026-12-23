<?php

namespace App\Support;

/** Where a page of a most-used list starts: below this count, the id settling equal ones. */
final readonly class BelowCount
{
    private function __construct(
        public int $count,
        public int $id,
    ) {}

    /**
     * From a decoded cursor's keys. A malformed one is a 422, never a query error.
     *
     * @param  list<int|float|string>|null  $keys
     */
    public static function fromKeys(?array $keys): ?self
    {
        return $keys === null ? null : new self(KeysetCursor::intKey($keys[0]), KeysetCursor::intKey($keys[1]));
    }
}
