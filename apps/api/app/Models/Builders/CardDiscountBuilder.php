<?php

namespace App\Models\Builders;

use App\Models\CardDiscount;
use Illuminate\Database\Eloquent\Builder;

/**
 * @extends Builder<CardDiscount>
 */
class CardDiscountBuilder extends Builder
{
    /**
     * Running today, first and last day included. The place detail, the `?card=`
     * filter and the card facet all read through this, so a card that is shown can
     * be filtered by and the other way round. "Today" is Uruguay's: the server's
     * UTC day ends three hours before the shops' does.
     */
    public function current(): self
    {
        $today = now((string) config('places.card_discounts.catalog.timezone'))->toDateString();

        return $this
            ->where(function (self $q) use ($today): void {
                $q->whereNull('card_discounts.starts_on')->orWhere('card_discounts.starts_on', '<=', $today);
            })
            ->where(function (self $q) use ($today): void {
                $q->whereNull('card_discounts.ends_on')->orWhere('card_discounts.ends_on', '>=', $today);
            });
    }
}
