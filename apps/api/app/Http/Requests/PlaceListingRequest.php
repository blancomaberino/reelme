<?php

namespace App\Http\Requests;

use App\Models\Dish;
use App\Support\Places\PlaceFilters;
use App\Support\Places\PlaceOrder;
use DateTimeInterface;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Validates the personal + per-user place listings (T-071, ADR-071): the "my
 * places" listing (`GET /me/places`) and a user's public places listing
 * (`GET /users/{username}/places`). Both take the same faceted filters —
 * country, type (cuisine), tags, dish — over the same dataset as the
 * corresponding map, plus keyset pagination. (Distinct from {@see PlaceListRequest}, which
 * creates/edits a saved place *list* — this filters a *listing* of places.)
 * Auth is enforced by route middleware, not here.
 */
class PlaceListingRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        // country codes are case-insensitive; canonicalise to upper so the
        // char(2) column comparison matches regardless of client casing.
        if (is_string($country = $this->query('country'))) {
            $this->merge(['country' => strtoupper($country)]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'q' => ['nullable', 'string', 'max:120'],
            'country' => ['nullable', 'string', 'size:2', 'alpha'],
            'type' => ['nullable', 'string', 'max:64'],
            // "…of my places that do pasta" (T-157). See PlaceIndexRequest for
            // why this minimum is the friendly half and not the real floor.
            'dish' => ['nullable', 'string', 'min:'.Dish::MIN_QUERY, 'max:'.Dish::MAX_NAME],
            'tags' => ['nullable', 'array', 'max:10'],
            'tags.*' => ['string', 'max:96'],
            'sort' => ['nullable', Rule::in([PlaceOrder::RECENT, PlaceOrder::POPULAR])],
            // "…and open right now" (T-158). A cheap boolean, but the answer is
            // not: a place with no structured hours or no timezone is EXCLUDED,
            // never assumed open — {@see PlaceQueryBuilder::openNow()}.
            'open_now' => ['nullable', 'boolean'],
            // "Only places running an offer I could redeem right now" (T-047).
            'has_offers' => ['nullable', 'boolean'],
            'limit' => ['nullable', 'integer', 'between:1,100'],
            'cursor' => ['nullable', 'string', 'max:1024'],
        ];
    }

    public function filters(DateTimeInterface $at): PlaceFilters
    {
        return new PlaceFilters(
            name: (string) $this->validated('q'),
            country: $this->validated('country'),
            cuisine: $this->validated('type'),
            tags: array_values($this->validated('tags') ?? []),
            dish: (string) $this->validated('dish'),
            openAt: $this->validated('open_now') ? $at : null,
            withOffer: (bool) $this->validated('has_offers'),
        );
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
