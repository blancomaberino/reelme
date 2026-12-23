<?php

namespace App\Http\Requests;

use App\Http\Requests\Concerns\ParsesNearPoint;
use App\Models\Dish;
use App\Repositories\Contracts\PaymentCardRepository;
use App\Support\Places\Nearby;
use App\Support\Places\PlaceFilters;
use App\Support\Places\PlaceOrder;
use DateTimeInterface;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Validates the public place index query (T-030, 03 §2.6). `near` arrives as a
 * comma-joined `lat,lng`; it is split here into named, range-checked fields.
 * `sort=distance` is only meaningful relative to a point, so it requires `near`.
 */
class PlaceIndexRequest extends FormRequest
{
    use ParsesNearPoint;

    public const DEFAULT_RADIUS_M = 2000;

    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $this->mergeNearPoint();
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'q' => ['nullable', 'string', 'max:120'],
            'tags' => ['nullable', 'array', 'max:10'],
            'tags.*' => ['string', 'max:96'],
            'card' => ['nullable', 'string', 'max:64'],
            // Any of these: "with my cards" sends the ones the person chose.
            'cards' => ['nullable', 'array', 'max:'.PaymentCardRepository::MAX],
            'cards.*' => ['string', 'max:64'],
            // "…that do pasta" (T-157). The minimum gives the caller a 422
            // instead of a silently empty page; the REAL floor is
            // `Dish::MIN_QUERY` on the normalized needle in
            // {@see PlaceQueryBuilder::servingDish()}, because this rule counts
            // raw characters and `?dish=p.` would clear it.
            'dish' => ['nullable', 'string', 'min:'.Dish::MIN_QUERY, 'max:'.Dish::MAX_NAME],
            // "…and open right now" (T-158). A cheap boolean, but the answer is
            // not: a place with no structured hours or no timezone is EXCLUDED,
            // never assumed open — {@see PlaceQueryBuilder::openNow()}.
            'open_now' => ['nullable', 'boolean'],
            ...$this->nearRules(),
            'radius_m' => ['nullable', 'integer', 'between:1,'.Nearby::MAX_METRES],
            'influencer_id' => ['nullable', 'integer', 'min:1'],
            'sort' => ['nullable', Rule::in([PlaceOrder::RECENT, PlaceOrder::POPULAR, PlaceOrder::DISTANCE])],
            'limit' => ['nullable', 'integer', 'between:1,100'],
            'cursor' => ['nullable', 'string', 'max:1024'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return $this->nearMessages();
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function ($v) {
            if ($this->input('sort') === PlaceOrder::DISTANCE && ! is_string($this->query('near'))) {
                $v->errors()->add('sort', 'sort=distance requires the near parameter.');
            }
            // `open_now` has to ride a point, for the same reason `sort=distance`
            // does — except here the reason is cost, not meaning. The filter is a
            // correlated EXISTS over `place_open_periods`, and without
            // `ST_DWithin` to cut the candidate set first there is nothing at all
            // between an unauthenticated `?open_now=1` and the opening periods of
            // every publicly visible place. The personal listings are scoped to
            // one user; this was the only surface with no bound whatsoever.
            //
            // Be precise about how much this buys, because the honest answer is
            // "less than it looks". `radius_m` tops out at 50km — around 7,850
            // km², some fifteen times Montevideo — so for the corpus we actually
            // have, a point inside the city still encloses nearly all of it, and
            // at that selectivity the planner drops the GiST bound for a
            // sequential scan.
            //
            // An earlier version of this comment credited the `(created_at, id)`
            // index added in the same release with "genuinely capping the work".
            // That is true only for `sort=recent`, and review pointed out that
            // it is not the query this feature sends: Tonight always asks with
            // `sort=distance` (see `useTonight`), which orders by
            // `ST_Distance(...)` rather than the KNN `<->` operator, so NO index
            // can serve that ordering and the whole `ST_DWithin`-filtered set is
            // materialized and sorted on every page. On the distance path this
            // rule and `radius_m` are the ONLY bounds there are — which is an
            // argument for keeping this rule, not against it, and an argument
            // against believing a comment that has not been re-read since the
            // sort it describes stopped being the default one.
            //
            // The map is NOT covered by this and is not comparably bounded: its
            // bbox is capped at 90° of span (MapViewport, and not for a list, which
            // its own rows bound), which is a sanity check rather than a viewport,
            // so a hostile caller can ask for the same set there. Left alone
            // deliberately — narrowing the map's span is a product decision about
            // how far a user may zoom out, not a validation fix.
            //
            // Guarded on the base rule so the two messages under this key cannot
            // contradict each other: `?open_now=yes` fails `boolean` above, and
            // `boolean()` here (filter_var) would read the same value as true and
            // add a second, unrelated complaint about `near`.
            if (! $v->errors()->has('open_now')
                && $this->boolean('open_now')
                && ! is_string($this->query('near'))) {
                $v->errors()->add('open_now', 'open_now requires the near parameter.');
            }
        });
    }

    public function filters(DateTimeInterface $at): PlaceFilters
    {
        return new PlaceFilters(
            name: (string) $this->validated('q'),
            tags: array_values($this->validated('tags') ?? []),
            card: (string) $this->validated('card'),
            cards: array_values($this->validated('cards') ?? []),
            dish: (string) $this->validated('dish'),
            openAt: $this->validated('open_now') ? $at : null,
            influencerId: $this->validated('influencer_id') === null ? null : (int) $this->validated('influencer_id'),
        );
    }

    /** Here the position also cuts: only what is around it. On the map it only measures. */
    public function nearby(): ?Nearby
    {
        $point = $this->nearPoint();

        return $point === null
            ? null
            : new Nearby($point, (int) ($this->validated('radius_m') ?? self::DEFAULT_RADIUS_M));
    }

    public function sort(): string
    {
        return (string) ($this->validated('sort') ?? PlaceOrder::RECENT);
    }

    public function limit(): int
    {
        return (int) ($this->validated('limit') ?? 25);
    }
}
