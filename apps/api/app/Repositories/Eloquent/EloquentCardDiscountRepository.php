<?php

namespace App\Repositories\Eloquent;

use App\Models\Builders\PlaceQueryBuilder;
use App\Models\CardDiscount;
use App\Models\Place;
use App\Repositories\Contracts\CardDiscountRepository;
use App\Services\Places\Discounts\CatalogDiscount;
use Closure;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

class EloquentCardDiscountRepository implements CardDiscountRepository
{
    /** @return Collection<int, CardDiscount> */
    public function catalog(): Collection
    {
        return CardDiscount::query()->orderBy('id')->get();
    }

    public function catalogCounts(): array
    {
        $issuers = CardDiscount::query()->toBase()
            ->groupBy('issuer')
            ->selectRaw('issuer, COUNT(*) AS total, COUNT(*) FILTER (WHERE jsonb_array_length(points) > 0) AS located')
            ->get();

        return [
            'located' => (int) $issuers->sum('located'),
            'issuers' => $issuers->mapWithKeys(fn ($row) => [(string) $row->issuer => (int) $row->total])->all(),
        ];
    }

    public function replaceCatalog(array $discounts, Closure $match): array
    {
        return DB::transaction(function () use ($discounts, $match): array {
            $now = now();
            foreach (array_chunk($discounts, 200) as $chunk) {
                CardDiscount::query()->upsert(
                    array_map(fn (CatalogDiscount $d) => $d->toRow() + ['created_at' => $now, 'updated_at' => $now], $chunk),
                    ['external_id'],
                    [...array_diff(array_keys($chunk[0]->toRow()), ['external_id']), 'updated_at'],
                );
            }
            CardDiscount::query()
                ->whereNotIn('external_id', array_map(fn (CatalogDiscount $d) => $d->externalId, $discounts))
                ->delete();

            $catalog = $this->catalog();
            $places = $assigned = 0;

            $this->placesWithPoint()
                ->whereIn('country_code', Place::DISCOUNT_COUNTRIES)
                ->whereNull('merged_into_place_id')
                ->chunkById(500, function (Collection $chunk) use ($catalog, $match, &$places, &$assigned): void {
                    foreach ($chunk as $place) {
                        $ids = $match($place, $this->pointOf($place), $catalog);
                        $place->cardDiscounts()->sync($ids);
                        $places++;
                        $assigned += $ids === [] ? 0 : 1;
                    }
                });

            return ['places' => $places, 'assigned' => $assigned];
        });
    }

    public function reassign(int $placeId, Closure $match): void
    {
        DB::transaction(function () use ($placeId, $match): void {
            $place = $this->placesWithPoint()->lockForUpdate()->find($placeId);
            if ($place === null) {
                return;
            }

            // Shared, so a sync cannot delete a row between the match and the insert.
            $catalog = CardDiscount::query()->orderBy('id')->sharedLock()->get();
            $place->cardDiscounts()->sync($match($place, $this->pointOf($place), $catalog));
        });
    }

    /** Places with their coordinates read in the same query, rather than one more each. */
    private function placesWithPoint(): PlaceQueryBuilder
    {
        return Place::query()
            ->select(['places.id', 'places.name', 'places.region', 'places.city', 'places.country_code'])
            ->selectRaw('ST_Y(location::geometry) AS lat, ST_X(location::geometry) AS lng');
    }

    /** @return array{lat: float, lng: float} */
    private function pointOf(Place $place): array
    {
        return ['lat' => (float) $place->getAttribute('lat'), 'lng' => (float) $place->getAttribute('lng')];
    }

    public function loadCurrentFor(Place $place): void
    {
        $place->load(['cardDiscounts' => fn ($q) => $q->current()
            ->orderByRaw('card_discounts.percent DESC NULLS LAST')->orderBy('card_discounts.card')->orderBy('card_discounts.id')]);
    }

    public function cardFacet(int $limit): array
    {
        // What the videos said, plus the imported list. The label expression is the
        // one `?card=` filters by, so every card listed here finds something.
        $mentioned = Place::query()
            ->publiclyVisible()
            ->join('place_sources', 'place_sources.place_id', '=', 'places.id')
            ->crossJoin(DB::raw('LATERAL jsonb_array_elements('.Place::DISCOUNTS_JSONB.') AS d'))
            ->whereRaw(Place::DISCOUNT_HAS_TERMS)
            ->selectRaw(Place::DISCOUNT_CARD_SQL.' AS card, places.id AS place_id, 1 AS rank');

        $imported = Place::query()
            ->publiclyVisible()
            ->join('place_card_discount', 'place_card_discount.place_id', '=', 'places.id')
            ->joinSub(CardDiscount::query()->current()->select(['id', 'card']), 'current_discounts', 'current_discounts.id', '=', 'place_card_discount.card_discount_id')
            ->selectRaw('current_discounts.card AS card, places.id AS place_id, 0 AS rank');

        return DB::query()
            ->fromSub($mentioned->unionAll($imported), 't')
            ->whereRaw("card IS NOT NULL AND card <> ''")
            // Any case is one card, as it is for the filter; the imported list's
            // spelling is the one shown.
            ->groupByRaw('lower(card)')
            ->selectRaw('(array_agg(card ORDER BY rank, card))[1] AS card, COUNT(DISTINCT place_id) AS uses')
            ->orderByDesc('uses')
            ->orderBy('card')
            ->limit($limit)
            ->get()
            ->map(fn ($row) => ['card' => (string) $row->card, 'count' => (int) $row->uses])
            ->all();
    }
}
