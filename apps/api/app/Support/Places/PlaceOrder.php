<?php

namespace App\Support\Places;

use App\Models\Builders\PlaceQueryBuilder;
use App\Models\Place;
use App\Support\KeysetCursor;
use LogicException;

/**
 * How a listing is sorted and where its page starts. The order, the keys a cursor
 * carries and the condition that resumes from them have to agree, or a page repeats
 * with no error anywhere: they are decided here and in
 * {@see PlaceQueryBuilder::inOrder()}, and nowhere else. The id settles ties.
 */
final readonly class PlaceOrder
{
    public const RECENT = 'recent';

    public const POPULAR = 'popular';

    public const DISTANCE = 'distance';

    /**
     * @param  array{int|float|string, int}|null  $after  the sorted value and id of the last place seen
     */
    private function __construct(
        public string $name,
        public ?Nearby $from = null,
        public ?array $after = null,
    ) {}

    /** By name. Distance needs somewhere to measure from; without it, the newest first. */
    public static function by(string $name, ?Nearby $from = null): self
    {
        return match (true) {
            $name === self::POPULAR => new self(self::POPULAR),
            $name === self::DISTANCE && $from !== null => new self(self::DISTANCE, $from),
            default => new self(self::RECENT),
        };
    }

    /**
     * From a decoded cursor's keys. A malformed one is a 422, never a query error.
     *
     * @param  list<int|float|string>|null  $keys
     */
    public function after(?array $keys): self
    {
        if ($keys === null) {
            return $this;
        }

        $value = match ($this->name) {
            self::POPULAR => KeysetCursor::intKey($keys[0]),
            self::DISTANCE => KeysetCursor::floatKey($keys[0]),
            default => KeysetCursor::timestampKey($keys[0]),
        };

        return new self($this->name, $this->from, [$value, KeysetCursor::intKey($keys[1])]);
    }

    /**
     * The keys of a page's last place.
     *
     * @return array{int|float|string, int}
     */
    public function keysOf(Place $place): array
    {
        return [
            match ($this->name) {
                self::POPULAR => (int) $place->shares_count,
                // Without it every page would start again from zero.
                self::DISTANCE => (float) ($place->getAttribute('distance') ?? throw new LogicException('Sorted by a distance that was not selected.')),
                default => $place->created_at->format('Y-m-d H:i:s.u'),
            },
            $place->id,
        ];
    }
}
