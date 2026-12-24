<?php

namespace App\Http\Requests;

use App\Http\Requests\Concerns\ParsesNearPoint;
use App\Models\Dish;
use App\Repositories\Contracts\PaymentCardRepository;
use App\Services\Map\MapViewport;
use App\Support\Places\PlaceFilters;
use DateTimeInterface;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Validates a map viewport query (T-029, 03 §3.3). `bbox` arrives as a
 * comma-joined `minLng,minLat,maxLng,maxLat`; it is split here into named,
 * range-checked fields. A bbox crossing the antimeridian (minLng > maxLng) is
 * rejected for M2 — see MapController. How wide it may be depends on what else
 * bounds the answer: {@see MapViewport::respond()}.
 */
class MapPlacesRequest extends FormRequest
{
    use ParsesNearPoint;

    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        // Same guard as {@see ParsesNearPoint::mergeNearPoint()}: an array
        // `?bbox[]=…` would be cast to string here, before the `string` rule can
        // reject it, and the warning surfaces as a 500 rather than a 422.
        $bbox = $this->query('bbox');
        $parts = is_string($bbox) ? array_map('trim', explode(',', $bbox)) : [];
        // As numbers, and before any rule: `gt` and `lt` write a text number out in
        // full, and `1e1000000000` is a gigabyte of zeros. Always merged, so the edges
        // cannot come in by their own names either; a missing one fails `required`.
        $edge = fn (int $i): ?float => count($parts) === 4 && is_numeric($parts[$i]) && is_finite((float) $parts[$i])
            ? (float) $parts[$i]
            : null;
        $this->merge(['minLng' => $edge(0), 'minLat' => $edge(1), 'maxLng' => $edge(2), 'maxLat' => $edge(3)]);

        $this->mergeNearPoint();
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'bbox' => ['required', 'string'],
            'minLng' => ['required', 'numeric', 'between:-180,180'],
            'minLat' => ['required', 'numeric', 'between:-90,90', 'lt:maxLat'],
            'maxLng' => ['required', 'numeric', 'between:-180,180', 'gt:minLng'],
            'maxLat' => ['required', 'numeric', 'between:-90,90'],
            'zoom' => ['required', 'integer', 'between:1,20'],
            'cuisine' => ['nullable', 'string', 'max:64'],
            'price_range' => ['nullable', 'integer', 'between:1,4'],
            'card' => ['nullable', 'string', 'max:64'],
            // Any of these: "with my cards" sends the ones the person chose.
            'cards' => ['nullable', 'array', 'max:'.PaymentCardRepository::MAX],
            'cards.*' => ['string', 'max:64'],
            // The viewer's own position (T-156). Optional: the map works without
            // it, and every viewer-relative field on a pin is ABSENT rather than
            // faked when it is missing.
            ...$this->nearRules(),
            // "…that do pasta", on the surface where that question is actually
            // asked (T-157). A FormRequest ignores unknown parameters, so
            // omitting this rule would not 422 `?dish=` on the map — it would
            // return the whole viewport with a 200, which is precisely the
            // "the caller believes they filtered" failure servingDish() guards
            // against, relocated to the surface that forgot the filter.
            'dish' => ['nullable', 'string', 'min:'.Dish::MIN_QUERY, 'max:'.Dish::MAX_NAME],
            // "…and open right now" (T-158). A cheap boolean, but the answer is
            // not: a place with no structured hours or no timezone is EXCLUDED,
            // never assumed open — {@see PlaceQueryBuilder::openNow()}.
            'open_now' => ['nullable', 'boolean'],
            'tags' => ['nullable', 'array', 'max:10'],
            'tags.*' => ['string', 'max:96'],
            'filter' => ['nullable', Rule::in(['all', 'following', 'mine'])],
            // Restrict the map to a single owned place list (T-062 → map filter).
            'list' => ['nullable', 'integer'],
        ];
    }

    /** `$at` is the response's one clock, for "open now". */
    public function filters(DateTimeInterface $at): PlaceFilters
    {
        return new PlaceFilters(
            cuisine: $this->validated('cuisine') ?: null,
            priceRange: $this->validated('price_range') === null ? null : (int) $this->validated('price_range'),
            tags: array_values($this->validated('tags') ?? []),
            card: (string) $this->validated('card'),
            cards: array_values($this->validated('cards') ?? []),
            dish: (string) $this->validated('dish'),
            openAt: $this->validated('open_now') ? $at : null,
        );
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'maxLng.gt' => 'A bbox crossing the antimeridian is not supported.',
            'minLat.lt' => 'minLat must be south of maxLat.',
            // Shared with `/places`, because the parse is. Without them the map
            // answers `?near=-34.90` with "The near lat field is required when
            // near is present." — naming `nearLat`, a field the caller never sent
            // and will not find in any documentation — while the sibling endpoint
            // answers the same input with `near must be "lat,lng"`. One parameter,
            // two endpoints, two stories about it.
            ...$this->nearMessages(),
        ];
    }
}
