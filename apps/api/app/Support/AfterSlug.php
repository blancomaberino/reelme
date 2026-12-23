<?php

namespace App\Support;

/** Where a page of an alphabetical list starts: past this slug, the id settling equal ones. */
final readonly class AfterSlug
{
    private function __construct(
        public string $slug,
        public int $id,
    ) {}

    /**
     * From a decoded cursor's keys. A malformed one is a 422, never a query error.
     *
     * @param  list<int|float|string>|null  $keys
     */
    public static function fromKeys(?array $keys): ?self
    {
        return $keys === null ? null : new self((string) $keys[0], KeysetCursor::intKey($keys[1]));
    }
}
