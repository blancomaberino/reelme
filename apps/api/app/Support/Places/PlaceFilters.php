<?php

namespace App\Support\Places;

use App\Models\Builders\PlaceQueryBuilder;
use DateTimeInterface;

/**
 * What a listing or a map is narrowed by; whatever is left out does not filter. Each
 * request fills in the ones it accepts, and {@see PlaceQueryBuilder::matching()}
 * applies them all, so no surface can take one and drop it.
 */
final readonly class PlaceFilters
{
    /**
     * @param  list<string>  $tags  all of them
     * @param  list<string>  $cards  any of them, and `$card` as well when both are given
     * @param  DateTimeInterface|null  $openAt  open at this instant
     * @param  int|null  $influencerId  a video of theirs, published or not
     */
    public function __construct(
        public string $name = '',
        public ?string $country = null,
        public ?string $cuisine = null,
        public ?int $priceRange = null,
        public array $tags = [],
        public string $card = '',
        public array $cards = [],
        public string $dish = '',
        public ?DateTimeInterface $openAt = null,
        public bool $withOffer = false,
        public ?int $influencerId = null,
    ) {}
}
