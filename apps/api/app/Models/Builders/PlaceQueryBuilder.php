<?php

namespace App\Models\Builders;

use App\Enums\PlaceStatus;
use App\Enums\ShareStatus;
use App\Models\CardDiscount;
use App\Models\Dish;
use App\Models\HiddenPlace;
use App\Models\Influencer;
use App\Models\Offer;
use App\Models\Place;
use App\Models\PlaceOpenPeriod;
use App\Models\User;
use App\Support\Places\Nearby;
use App\Support\Places\PlaceFilters;
use App\Support\Places\PlaceOrder;
use App\Support\Places\PlaceScope;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;

/**
 * The Place query vocabulary (T-106), moved off the model.
 *
 * These were six `scopeX()` methods on `Place`, which is 40% of why that model
 * was the highest-degree node in the codebase: every one of them is a query
 * concern, not a persistence or relationship concern. As real methods on a
 * dedicated builder the call sites are unchanged — `Place::query()
 * ->publiclyVisible()` still reads exactly the same — but they are now
 * discoverable in one file and typed rather than magic.
 *
 * Returned from {@see Place::newEloquentBuilder()}, so every `Place` query
 * starts here.
 *
 * @extends Builder<Place>
 */
class PlaceQueryBuilder extends Builder
{
    /** What a place card or pin shows, and the columns its cursor and sort read. */
    private const SUMMARY_COLUMNS = [
        'id', 'name', 'slug', 'status', 'cuisine_primary', 'price_range',
        'city', 'country_code', 'image_url', 'thumbnail_url', 'shares_count', 'google_rating',
        'google_rating_count', 'opening_hours_periods_json', 'timezone', 'created_at',
    ];

    /**
     * Places visible on public read surfaces (map, browse index): pending +
     * active — a first auto-publish is on the map immediately (02 §3.8, the
     * documented deviation from "active only") — never merged tombstones.
     */
    public function publiclyVisible(): self
    {
        $this->whereIn('status', PlaceStatus::matchable())
            ->whereNull('merged_into_place_id');

        return $this;
    }

    /** The visible places of a scope. */
    public function within(PlaceScope $scope): self
    {
        $this->publiclyVisible();

        if ($scope->mine !== null) {
            $this->mine($scope->mine);
        }
        if ($scope->publishedBy !== null) {
            $this->publishedBy($scope->publishedBy);
        }
        if ($scope->followedBy !== null) {
            $this->followedBy($scope->followedBy);
        }
        if ($scope->promotedBy !== null) {
            $this->promotedBy($scope->promotedBy);
        }
        if ($scope->list !== null) {
            $this->whereIn('places.id', DB::table('place_list_items')->select('place_id')->where('place_list_id', $scope->list->id));
        }

        return $this;
    }

    /** Every filter that is set, all at once. A new one is applied here and nowhere else. */
    public function matching(PlaceFilters $filters): self
    {
        if ($filters->country !== null) {
            $this->where('places.country_code', $filters->country);
        }
        if ($filters->cuisine !== null) {
            $this->where('places.cuisine_primary', $filters->cuisine);
        }
        if ($filters->priceRange !== null) {
            $this->where('places.price_range', $filters->priceRange);
        }
        if ($filters->dish !== '') {
            $this->servingDish($filters->dish);
        }
        if ($filters->withOffer) {
            $this->havingActiveOffer();
        }
        if ($filters->openAt !== null) {
            $this->openNow($filters->openAt);
        }
        if ($filters->influencerId !== null) {
            $this->fromInfluencer($filters->influencerId);
        }

        return $this->named($filters->name)
            ->allTagSlugs($filters->tags)
            ->withPaymentCard($filters->card)
            ->withAnyPaymentCard($filters->cards);
    }

    /** Sorted, and starting after the last place seen. */
    public function inOrder(PlaceOrder $order): self
    {
        if ($order->name === PlaceOrder::DISTANCE && $order->from !== null) {
            return $this->nearestFirst($order->from, $order->after);
        }

        // Row-value comparisons, so rows inserted meanwhile leave no gap or repeat.
        [$column, $value] = $order->name === PlaceOrder::POPULAR
            ? ['shares_count', '?']
            : ['created_at', '?::timestamp'];

        if ($order->after !== null) {
            $this->whereRaw("({$column}, id) < ({$value}, ?)", $order->after);
        }

        return $this->orderByDesc($column)->orderByDesc('id');
    }

    /**
     * The cursor's distance is bound as a float, which PHP writes with 14 significant
     * digits. That is exact only because {@see Nearby} is at most 50 km here
     * (`PlaceIndexRequest`): five digits of metres and eight decimals, measured over
     * 3000 distances. At 6983 km one comes back shorter than the row it came from, and
     * that row repeats on the next page. So before raising that cap, or changing the
     * expression, bind it as `%.17G` into a `?::double precision`.
     *
     * @param  array{int|float|string, int}|null  $after
     */
    private function nearestFirst(Nearby $from, ?array $after): self
    {
        [$distance, $point] = self::distanceFrom($from->point);

        if ($after !== null) {
            $this->whereRaw("({$distance}, id) > (?, ?)", [...$point, ...$after]);
        }

        return $this->orderByRaw("{$distance} ASC, id ASC", $point);
    }

    /** By how the name starts, or something close to it. Nothing left of it to look for matches everything. */
    private function named(string $name): self
    {
        $normalized = Place::normalizeName($name);
        if ($normalized === '') {
            return $this;
        }

        // The prefix rides the trigram index; `%` (pg_trgm) catches near misses.
        return $this->where(function (self $either) use ($normalized): void {
            $either->where('normalized_name', 'like', $normalized.'%')
                ->orWhereRaw('normalized_name % ?', [$normalized]);
        });
    }

    /** With a video of theirs, published or not: {@see promotedBy()} is the published ones. */
    private function fromInfluencer(int $influencerId): self
    {
        return $this->whereExists(fn ($sub) => $sub->from('place_sources')
            ->join('source_posts', 'source_posts.id', '=', 'place_sources.source_post_id')
            ->whereColumn('place_sources.place_id', 'places.id')
            ->where('source_posts.influencer_id', $influencerId));
    }

    /** The point as `lat` and `lng`, read in the same query instead of one more per place. */
    public function selectPoint(): self
    {
        return $this->selectRaw('ST_Y(places.location::geometry) AS lat, ST_X(places.location::geometry) AS lng');
    }

    /**
     * The columns of a place in a list or on the map, with its point. Leaves out
     * the reviews, gallery and other JSON only the detail shows, which are most of
     * the row. A column missing here reads as null, so a field added to a card is
     * added here too.
     */
    public function selectSummary(): self
    {
        return $this->select(array_map(fn (string $column) => 'places.'.$column, self::SUMMARY_COLUMNS))
            ->selectPoint();
    }

    /**
     * Load what a card needs to fall back to the video's own picture, and any
     * other relations of the post. Name those here, not in a second `with()`:
     * Laravel would replace the narrowed loads with whole rows.
     *
     * @param  list<string>  $postRelations
     */
    public function withPoster(array $postRelations = []): self
    {
        return $this->with([
            'primarySource' => fn ($q) => $q->select(['id', 'place_id', 'source_post_id']),
            'primarySource.sourcePost' => fn ($q) => $q->forCard(),
            'primarySource.sourcePost.mediaAssets' => fn ($q) => $q->thumbnails(),
            ...array_map(fn (string $relation) => 'primarySource.sourcePost.'.$relation, $postRelations),
        ]);
    }

    /**
     * Places carrying ALL of the given tag slugs (AND) — each selected tag
     * narrows the results, the way a multi-select filter is expected to (picking
     * more tags returns fewer, not more, places). One EXISTS per distinct slug,
     * every one required.
     *
     * @param  list<string>  $slugs
     */
    public function allTagSlugs(array $slugs): self
    {
        if ($slugs === []) {
            return $this;
        }

        foreach (array_unique($slugs) as $slug) {
            $this->whereExists(fn ($sub) => $sub->from('place_tag')
                ->join('tags', 'tags.id', '=', 'place_tag.tag_id')
                ->whereColumn('place_tag.place_id', 'places.id')
                ->where('tags.slug', $slug));
        }

        return $this;
    }

    /**
     * Places serving a matching dish (T-157) — the filter behind "five places
     * near me that do pasta", which neither `cuisine_primary` (`italian`) nor the
     * vibe chips can answer.
     *
     * Matches the normalized dish text as a SUBSTRING, so `?dish=pasta` finds
     * "Pasta al pesto", "Pastas caseras" and "Lasagna de pasta". That favours
     * recall over precision on purpose — a discovery filter that misses the
     * plural of the word someone typed is worse than one that occasionally
     * offers a near neighbour.
     *
     * Case- and accent-insensitivity comes from both sides reducing through
     * {@see Dish::normalizeName()}; because that leaves only `[a-z0-9 ]`, the
     * needle cannot smuggle a LIKE wildcard into the pattern, and it reaches
     * Postgres as a bound parameter regardless.
     *
     * Two floors, both of which must be here rather than only in the request —
     * this builder is callable from anywhere, and a guard that lives only in a
     * FormRequest protects only the callers that happen to use one:
     *
     * - **{@see Dish::MIN_QUERY}**, applied to the NORMALIZED needle. Below three
     *   characters pg_trgm extracts no trigram, `dishes_name_normalized_trgm`
     *   goes unused, and the filter becomes a sequential scan of every dish we
     *   know on a public route. `?dish=p.` clears a raw-string `min:` and reduces
     *   to one character, which is exactly why the check is on the needle.
     * - **A term that normalizes away entirely** (`?dish=!!!`) matches NOTHING
     *   rather than falling through. A filter that silently becomes "every place"
     *   when it cannot understand its input is worse than an empty result: the
     *   caller believes they filtered.
     *
     * Only PUBLISHED sources count. `ShareModerator::takeDown()` nulls
     * `published_at` without deleting the source, so without this predicate a
     * contribution moderation pulled — a DMCA removal included — would stay
     * SEARCHABLE, and `?dish=` would be a corpus-wide oracle for finding it.
     *
     * Search is the half this closes, and the distinction is worth stating
     * precisely rather than implying the stronger claim: `PlaceController::show()`
     * loads a place's sources WITHOUT a `published()` filter, so a taken-down
     * source's dish names still render for someone who already has the place's
     * id. That is unchanged, pre-existing behaviour — it was equally true when
     * these dishes were read out of the snapshot — and closing it means gating
     * the whole source load, which also moves attribution and tags. That belongs
     * in its own task, not smuggled in behind a filter.
     * What the gate does NOT do — stated because the first version of this
     * comment claimed the opposite, and a false premise beside a guard is what
     * stops the next reader checking: it does not keep this filter agreeing with
     * its older twin. Dish names are ALSO materialized as `TagKind::Dish` tags,
     * and `ShareModerator::takeDown()` nulls `published_at` WITHOUT re-running
     * `TagMaterializer` (`PlacePublisher::recountCounters()` recomputes counters
     * only). So after a take-down `?dish=milanesa` correctly returns nothing
     * while `?tags[]=<the dish slug>` still returns the place. The gate makes
     * THIS filter honest; the tag path's retraction is a separate, pre-existing
     * gap, and closing it means making take-down re-materialize tags.
     *
     * A BLOCKED account's source is deliberately NOT excluded here, though it is
     * excluded from the place detail's source load. Review proposed adding it;
     * {@see App\Services\Moderation\BlockUsers} forbids it in as many words —
     * "WHAT IS DELIBERATELY NOT AFFECTED: places … dropping a whole restaurant
     * off the map because one blocked account also shared it would punish the
     * blocker. Their ATTRIBUTION is hidden from the blocker's view; the pin
     * stays." A dish-derived match is the pin, not the attribution. So a blocker
     * can match a place on a dish whose claim they will not see credited, and
     * that is the policy working, not a leak.
     */
    public function servingDish(string $dish): self
    {
        $needle = Dish::normalizeName($dish);

        if (mb_strlen($needle) < Dish::MIN_QUERY) {
            return $this->whereRaw('false');
        }

        $this->whereExists(fn ($sub) => $sub->from('dishes')
            ->join('place_sources', 'place_sources.id', '=', 'dishes.place_source_id')
            ->whereColumn('place_sources.place_id', 'places.id')
            ->whereNotNull('place_sources.published_at')
            ->where('dishes.name_normalized', 'like', '%'.$needle.'%'));

        return $this;
    }

    /**
     * Select `has_active_offer` — whether the place has something redeemable
     * RIGHT NOW (T-042 badge, T-047 filter).
     *
     * One EXISTS subquery for the whole page, never a query per row: the map
     * draws hundreds of pins at once, so this must not become an N+1.
     *
     * Gated on the `active()` scope rather than the status column, because
     * nothing rewrites that column when a window closes overnight — a badge
     * built on the column alone promises an offer the till would refuse.
     */
    /**
     * Metres from a point, as PostGIS measures it on the `geography` column.
     *
     * PRIVATE, and paired with its bindings by {@see self::distanceFrom()}. The
     * expression is needed in two grammatical positions — aliased into a select
     * list, and unaliased in the ORDER BY and keyset predicate of
     * `sort=distance`, since Postgres will not accept a select alias in a WHERE
     * — so it cannot simply be hidden inside one method. But exposing the SQL
     * without the bindings shares the harmless half and leaves the dangerous
     * half to be retyped: the order is `[lng, lat]`, the reverse of how every
     * other line in this codebase says a coordinate, because that is the
     * argument order `ST_MakePoint` takes. Getting it backwards measures from a
     * mirrored point — a plausible ordering, no error, and no red test unless
     * the fixture's coordinates are asymmetric.
     */
    private const DISTANCE_SQL = 'ST_Distance(location, ST_MakePoint(?, ?)::geography)';

    /**
     * The distance expression and its bindings, together, for a caller that
     * needs to place it itself (an ORDER BY, a keyset comparison).
     *
     * @param  array{lat: float, lng: float}  $near
     * @return array{string, array{float, float}}
     */
    public static function distanceFrom(array $near): array
    {
        return [self::DISTANCE_SQL, [$near['lng'], $near['lat']]];
    }

    /**
     * Constrain to places within `$metres` of `$near`.
     *
     * Here rather than at the call sites for the reason
     * {@see self::DISTANCE_SQL} gives: the `[lng, lat]` binding order is the
     * dangerous half, and it was retyped in the two controllers that geofence —
     * four lines below a comment saying not to. A mirrored point produces a
     * plausible result set, no error, and no red test unless the fixture's
     * coordinates are asymmetric.
     *
     * Uses `ST_DWithin`, not a filter on the `distance` alias: DWithin is
     * index-assisted on the GIST index, and Postgres will not accept a select
     * alias in a WHERE anyway.
     *
     * @param  array{lat: float, lng: float}  $near
     */
    public function withinRadiusOf(array $near, int $metres): self
    {
        return $this->whereRaw(
            'ST_DWithin(location, ST_MakePoint(?, ?)::geography, ?)',
            [$near['lng'], $near['lat'], $metres],
        );
    }

    /**
     * Select metres from `$near` as `distance`.
     *
     * Call it AFTER any `select()`: `select()` REPLACES the select list while
     * `selectRaw()` appends, so adding the distance first silently drops it and
     * every row reports 0 — which is not null, so a `not->toBeNull()` test would
     * have passed.
     *
     * @param  array{lat: float, lng: float}  $near
     */
    public function withDistanceFrom(array $near): self
    {
        [$sql, $bindings] = self::distanceFrom($near);

        return $this->selectRaw($sql.' AS distance', $bindings);
    }

    public function withActiveOfferFlag(): self
    {
        return $this->withExists(['offers as has_active_offer' => self::onlyActiveOffers(...)]);
    }

    /** Narrow to places running an offer right now — the same gate as above. */
    public function havingActiveOffer(): self
    {
        return $this->whereHas('offers', self::onlyActiveOffers(...));
    }

    /**
     * Places that are OPEN at the given instant, in their own local time
     * (T-158).
     *
     * A place with no usable hours or no usable zone is EXCLUDED, not included:
     * {@see App\Services\Places\OpenPeriodMaterializer} writes it no rows, so
     * this semi-join drops it. That is the T-128/T-155 rule — "closed" is said
     * from the ABSENCE of a period and never from a guess — and here it is a
     * property of the data rather than a convention someone has to remember.
     *
     * `$at` is REQUIRED and has no default, for the same reason
     * {@see OpeningSchedule::stateAt()} demands one: `now()` inside the SQL would
     * read the DATABASE clock, so `travelTo()` could not move it and every test
     * of this filter would be untestable in the one way that matters. It is
     * bound as a parameter and converted per row with `AT TIME ZONE`, which is
     * what makes the answer DST-correct — the stored spans are local wall-clock,
     * so the only conversion needed is "what time is it there".
     *
     * WIRED ON ALL THREE PLACE SURFACES — the public index, the personal
     * listings and the map. A filter one surface silently drops returns a 200
     * the caller believes was filtered, which is what `?dish=` shipped with on
     * the map in T-157 and had to fix in review; the surface table in
     * `OpenPeriodTest` is what keeps a fourth one from repeating it.
     *
     * The containment test is the same shape as `stateAt()`'s, deliberately: a
     * span may end past the week's end (that is how a Saturday-night-into-Sunday
     * service stays a forward interval), so the instant is tested in BOTH the
     * current week and the next.
     */
    public function openNow(DateTimeInterface $at): self
    {
        $table = (new PlaceOpenPeriod)->getTable();

        // The instant's position in the row's OWN local week, in minutes from
        // Sunday 00:00.
        //
        // The zone is read from THIS table, not from `places`: these are the
        // values the materializer proved Postgres can resolve, and `AT TIME
        // ZONE` throws on anything else — on a public listing that is a 500 for
        // everyone rather than a missing cue for one venue.
        //
        // `EXTRACT(DOW …)` is 0 for Sunday, which is also Google's day 0 and so
        // the numbering `open_minute` is already in. No translation to get wrong.
        // Bound as an ISO-8601 string WITH ITS OFFSET and cast explicitly, not
        // as a `DateTimeInterface`. Laravel's `prepareBindings()` formats a date
        // object with the connection's plain `Y-m-d H:i:s`, which drops the zone
        // — Postgres then reads the wall-clock digits in the SERVER's zone and
        // every answer is off by the difference. It is a silent, plausible
        // error: 20:00 in Montevideo arrived as 20:00 UTC and the venue looked
        // closed by exactly three hours.
        $instant = DateTimeImmutable::createFromInterface($at)
            ->setTimezone(new DateTimeZone('UTC'))
            ->format('Y-m-d H:i:sP');

        $localNow = "(?::timestamptz AT TIME ZONE {$table}.timezone)";
        // TWO references to the instant, not four. `EXTRACT(EPOCH FROM …::time)`
        // gives seconds since local midnight, so one term replaces the separate
        // HOUR and MINUTE extractions — Postgres does not common-subexpression
        // the `AT TIME ZONE` conversion, so each reference is a real repeat of
        // the cast (measured ~3µs per period row for the redundant pair;
        // negligible at a 300-pin viewport, but free to remove).
        //
        // `floor(… / 60)`, NOT `…::int / 60`. Casting the epoch to int ROUNDS
        // in Postgres, so a time carrying sub-second precision lands on the NEXT
        // minute: 20:59:59.6 gave 21:00, and a venue closing at 21:00 would have
        // read as shut for the last half second of every minute. The instant is
        // bound through `format('Y-m-d H:i:sP')`, which drops microseconds, so
        // this was unreachable — but only by a property of the binding two lines
        // below, which is exactly the kind of coupling that survives until
        // someone makes the format more precise. Verified equal to the
        // HOUR*60+MINUTE form it replaced across sub-second inputs.
        $minuteOfWeek = "(EXTRACT(DOW FROM {$localNow})::int * 1440"
            ." + floor(EXTRACT(EPOCH FROM {$localNow}::time) / 60)::int)";

        // Built once and counted from the FINAL string. Counting `?` in
        // `$minuteOfWeek` instead would silently under-fill the moment anything
        // interpolates that fragment twice — the bindings would then shift, and
        // PDO reports HY093 rather than a wrong answer, but only at runtime.
        $contains = "(({$minuteOfWeek} - {$table}.open_minute + 10080) % 10080)"
            ." < ({$table}.close_minute - {$table}.open_minute)";

        return $this->whereExists(function ($query) use ($table, $contains, $instant): void {
            $query->selectRaw('1')
                ->from($table)
                ->whereColumn($table.'.place_id', 'places.id')
                // Containment in the half-open span [open, close), MODULO the
                // week — which is what lets one comparison do the job of the two
                // {@see OpeningSchedule::stateAt()} makes ("test now in both the
                // current week and the next").
                //
                // They are the same test. A span has length L = close - open,
                // with 0 < L <= WEEK. If now >= open, (now - open) mod WEEK is
                // just now - open, and the test is the direct one. If now <
                // open, the term is now - open + WEEK, which is exactly the
                // "next week" candidate rebased — so a Saturday 22:00 → Sunday
                // 01:00 service still contains Sunday 00:30. The addend keeps
                // the dividend positive (Postgres `%` follows the sign of the
                // dividend), and an always-open span, where L = WEEK, matches
                // every instant, as it must.
                ->whereRaw($contains, array_fill(0, substr_count($contains, '?'), $instant));
        });
    }

    /**
     * The single definition of "an offer you could redeem right now", shared by
     * the badge and the filter so they cannot drift apart.
     *
     * A named method rather than an inline closure purely so the relation's
     * builder can be typed — `Offer::scopeActive()` is invisible to static
     * analysis through a bare `fn ($q)`.
     *
     * @param  Builder<Offer>  $query
     */
    private static function onlyActiveOffers(Builder $query): void
    {
        $query
            ->active()
            // ...and not SOLD OUT. `active()` answers "live right now" from the
            // status and window alone, which is the right question for T-043's
            // issue gate but not for a badge: an offer whose lifetime quota is
            // spent is live and un-redeemable, so advertising it sends someone
            // to a counter for a refusal.
            //
            // The per-USER and per-DAY quotas deliberately stay out of this.
            // Both depend on who is asking and on today's count, so they cannot
            // be a shared, cacheable property of the place — this flag means
            // "this venue has an offer running", not "you personally may redeem
            // it". {@see Offer::isRedeemable()} is still the only gate on
            // issuing.
            ->notSoldOut();
    }

    /**
     * Places with a discount for this card, bank or wallet (T-079), by the same
     * label they are shown with. Case-insensitive; blank is a no-op.
     */
    public function withPaymentCard(string $card): self
    {
        return $this->withAnyPaymentCard([$card]);
    }

    /**
     * Places with a discount for at least one of these cards; none is a no-op.
     *
     * @param  list<string>  $cards
     */
    public function withAnyPaymentCard(array $cards): self
    {
        $cards = array_values(array_unique(array_filter(
            array_map(fn (string $card) => mb_strtolower(trim($card)), $cards),
            fn (string $card) => $card !== '',
        )));
        if ($cards === []) {
            return $this;
        }
        $in = 'IN ('.implode(', ', array_fill(0, count($cards), '?')).')';

        // Both kinds of discount the place shows: what its videos mentioned, and the
        // imported list. Grouped, or the OR would escape every other filter here,
        // visibility included.
        $this->where(function (self $either) use ($cards, $in): void {
            // The indexed lookup first: a place it finds needs no JSON unpacked.
            $either->whereExists(CardDiscount::query()->current()
                ->join('place_card_discount', 'place_card_discount.card_discount_id', '=', 'card_discounts.id')
                ->whereColumn('place_card_discount.place_id', 'places.id')
                ->whereRaw("lower(card_discounts.card) {$in}", $cards)
            )->orWhereExists(fn ($sub) => $sub->from('place_sources')
                ->whereColumn('place_sources.place_id', 'places.id')
                ->whereRaw(Place::HAS_DISCOUNTS)
                ->whereRaw(
                    'EXISTS (SELECT 1 FROM jsonb_array_elements('.Place::DISCOUNTS_JSONB.
                    ') AS d WHERE lower('.Place::DISCOUNT_CARD_SQL.") {$in} AND ".Place::DISCOUNT_HAS_TERMS.')',
                    $cards,
                ));
        });

        return $this;
    }

    /**
     * Places traceable to accounts the user follows (T-037): a place_source
     * whose share belongs to a followed user, or whose source post is
     * credited to a followed influencer.
     */
    public function followedBy(User $user): self
    {
        // Two sets of ids rather than an OR over both, which probed every place in
        // view: 150 ms on a city whoever you follow, against 7 to 180 as you follow
        // more. A close-up pays for it, 5 ms against 11 (20 follows) to 180 (600).
        // Each needs its own followee type: a user and an influencer can have the same id.
        $followed = fn (string $type) => DB::table('follows')->select('followee_id')
            ->where('follower_user_id', $user->id)->where('followee_type', $type);

        $this->whereIn('places.id', $this->publishedSources()
            ->whereIn('shares.user_id', $followed('user'))
            ->union($this->publishedSources()
                ->join('source_posts', 'source_posts.id', '=', 'place_sources.source_post_id')
                ->whereIn('source_posts.influencer_id', $followed('influencer'))));

        return $this;
    }

    /**
     * Places evidenced by a user's PUBLISHED shares (T-036/T-071) — the public
     * subset behind their profile map and places list. Sibling to {@see mine()};
     * shared by ProfileController::map() and places() so the two views can never
     * disagree on what "their published places" means.
     */
    public function publishedBy(User $user): self
    {
        $this->whereHas(
            'sources.share',
            fn ($s) => $s->where('user_id', $user->id)->where('status', ShareStatus::Published),
        );

        return $this;
    }

    /**
     * Places an INFLUENCER is credited on — their posts, on published shares.
     *
     * The direct sibling of {@see publishedBy()}, and it exists for the same
     * reason that one does: the influencer profile's counter, its map, and its
     * places list are three views of one question, and until this scope existed
     * each had its own copy of the answer. They disagreed — a profile reading
     * "2 Lugares" one tap above a map saying "no places from this creator".
     *
     * Note the shape: `sources` joins `place_sources`, whose `source_post` is
     * where the influencer credit lives, while the PUBLISHED test is on the
     * share. A place is credited when SOME source satisfies both at once, which
     * is why this is one whereHas over the pair and not two.
     */
    public function promotedBy(Influencer $influencer): self
    {
        $this->whereHas(
            'sources',
            fn ($q) => $q
                ->whereHas('sourcePost', fn ($p) => $p->where('influencer_id', $influencer->id))
                ->whereHas('share', fn ($sh) => $sh->where('status', ShareStatus::Published)),
        );

        return $this;
    }

    /**
     * The caller's personal collection (T-071, ADR-071): a place is "mine" when
     * I published a share resolving to it, OR I saved it to one of my lists —
     * AND I have not soft-hidden that specific pin. A query scope over the
     * canonical (global, deduped) places; saving another user's place makes it
     * mine. The hide is per-PLACE ({@see HiddenPlace}), so removing one pin of a
     * multi-place post leaves its siblings — the earlier per-share dismissal hid
     * every place the share resolved to.
     */
    public function mine(User $user): self
    {
        $this
            // Not a pin I've removed from my map (per-place soft-hide).
            ->whereNotExists(fn ($h) => $h->from('hidden_places')
                ->whereColumn('hidden_places.place_id', 'places.id')
                ->where('hidden_places.user_id', $user->id))
            // One set of ids, not two EXISTS joined by OR: that made Postgres probe
            // every visible place for the few that are mine.
            ->whereIn('places.id', $this->publishedSources()
                // Shared by me through a published share.
                ->where('shares.user_id', $user->id)
                // OR saved to one of my lists. Not a group: that is its own map,
                // and what friends add to it is not my collection.
                ->union(DB::table('place_list_items')
                    ->select('place_list_items.place_id')
                    ->join('place_lists', 'place_lists.id', '=', 'place_list_items.place_list_id')
                    ->where('place_lists.is_group', false)
                    ->where('place_lists.user_id', $user->id)));

        return $this;
    }

    /**
     * Ids of the places behind PUBLISHED shares. A resolved-but-failed share must
     * not put a place on a map, nor whisper "someone you follow was here".
     */
    private function publishedSources(): QueryBuilder
    {
        return DB::table('place_sources')->select('place_sources.place_id')
            ->join('shares', 'shares.id', '=', 'place_sources.share_id')
            ->where('shares.status', ShareStatus::Published->value);
    }
}
