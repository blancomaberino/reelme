<?php

namespace App\Support;

/**
 * Where a page of published shares starts: strictly older than this share.
 *
 * The id settles shares published within the same second, which is all the column
 * keeps. The time stays the validated string the cursor carried.
 */
final readonly class PublishedBefore
{
    private function __construct(
        public string $publishedAt,
        public int $shareId,
    ) {}

    /**
     * From a decoded cursor's keys. A malformed one is a 422, never a query error.
     *
     * @param  list<int|float|string>|null  $keys
     */
    public static function fromKeys(?array $keys): ?self
    {
        return $keys === null
            ? null
            : new self(KeysetCursor::timestampKey($keys[0]), KeysetCursor::intKey($keys[1]));
    }
}
