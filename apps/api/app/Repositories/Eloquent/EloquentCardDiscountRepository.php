<?php

namespace App\Repositories\Eloquent;

use App\Models\Builders\CardDiscountBuilder;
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
    /** Held by whoever replaces the list, shared by those matching against it. Any number no other lock uses. */
    public const CATALOG_LOCK = 20_261_220;

    public function catalogCounts(): array
    {
        $issuers = CardDiscount::query()->notEnded()->toBase()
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
            DB::select('SELECT pg_advisory_xact_lock(?)', [self::CATALOG_LOCK]);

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

            // A place whose country was corrected to one with no discounts is not read below.
            $elsewhere = Place::query()->whereNotIn('country_code', Place::DISCOUNT_COUNTRIES)->select('id');
            DB::table('place_card_discount')
                ->whereIn('place_id', $elsewhere)
                ->delete();

            $catalog = $this->forMatching()->get();
            $wanted = [];
            $this->placesWithPoint()
                ->whereIn('country_code', Place::DISCOUNT_COUNTRIES)
                ->whereNull('merged_into_place_id')
                ->chunkById(500, function (Collection $chunk) use ($catalog, $match, &$wanted): void {
                    foreach ($chunk as $place) {
                        $wanted[$place->id] = $match($place, $this->pointOf($place), $catalog);
                    }
                });

            // Written after everything is matched: an insert locks its place until the
            // end, and somebody may be editing it.
            foreach (array_chunk($wanted, 500, preserve_keys: true) as $chunk) {
                $this->assign($chunk);
            }

            return ['places' => count($wanted), 'assigned' => count(array_filter($wanted))];
        });
    }

    public function reassign(int $placeId, Closure $match): void
    {
        DB::transaction(function () use ($placeId, $match): void {
            // Before the place is locked: the other way round deadlocks with a sync,
            // whose insert locks the place while it holds this. And before the list is
            // read, so it is never the one being replaced.
            DB::select('SELECT pg_advisory_xact_lock_shared(?)', [self::CATALOG_LOCK]);

            $place = $this->placesWithPoint()->lockForUpdate()->find($placeId);
            if ($place !== null) {
                $this->assign([$place->id => $match($place, $this->pointOf($place), $this->forMatching()->get())]);
            }
        });
    }

    /**
     * Leave each of these places with exactly these discounts, in three queries
     * for any number of them.
     *
     * @param  array<int, list<int>>  $wanted  discount ids by place id
     */
    private function assign(array $wanted): void
    {
        $gone = [];
        $new = [];
        $current = DB::table('place_card_discount')->whereIn('place_id', array_keys($wanted))->get()
            ->groupBy('place_id')->map(fn ($rows) => $rows->pluck('card_discount_id')->all());
        foreach ($wanted as $placeId => $ids) {
            $has = $current->get($placeId, []);
            foreach (array_diff($has, $ids) as $id) {
                $gone[] = [$placeId, $id];
            }
            foreach (array_diff($ids, $has) as $id) {
                $new[] = ['place_id' => $placeId, 'card_discount_id' => $id];
            }
        }

        foreach (array_chunk($gone, 500) as $pairs) {
            DB::table('place_card_discount')
                ->whereRaw('(place_id, card_discount_id) IN ('.implode(', ', array_fill(0, count($pairs), '(?, ?)')).')', array_merge(...$pairs))
                ->delete();
        }
        foreach (array_chunk($new, 500) as $rows) {
            DB::table('place_card_discount')->insert($rows);
        }
    }

    /**
     * Everything imported, running or not (dates are checked when shown), with what
     * matching reads and no more.
     */
    private function forMatching(): CardDiscountBuilder
    {
        return CardDiscount::query()->select(['id', 'merchant', 'departments', 'points', 'points_incomplete'])->orderBy('id');
    }

    /** Places with their coordinates read in the same query, rather than one more each. */
    private function placesWithPoint(): PlaceQueryBuilder
    {
        return Place::query()
            ->select(['id', ...Place::DISCOUNT_MATCH_FIELDS])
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
            ->whereRaw(Place::HAS_DISCOUNTS)
            ->whereRaw(Place::DISCOUNT_HAS_TERMS)
            ->selectRaw(Place::DISCOUNT_CARD_SQL.' AS card, places.id AS place_id, 1 AS rank');

        $imported = Place::query()
            ->publiclyVisible()
            ->join('place_card_discount', 'place_card_discount.place_id', '=', 'places.id')
            ->joinSub(CardDiscount::query()->current()->select(['id', 'card']), 'current_discounts', 'current_discounts.id', '=', 'place_card_discount.card_discount_id')
            ->selectRaw('current_discounts.card AS card, places.id AS place_id, 0 AS rank');

        return DB::query()
            ->fromSub($mentioned->unionAll($imported), 't')
            // A video's label has no limit; the filter refuses one over 64, and with it
            // every other card it was sent with.
            ->whereRaw("card IS NOT NULL AND card <> '' AND char_length(card) <= 64")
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
