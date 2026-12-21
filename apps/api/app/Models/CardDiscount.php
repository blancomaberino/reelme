<?php

namespace App\Models;

use App\Models\Builders\CardDiscountBuilder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;

/**
 * One card discount from Divicuenta's list, written only by
 * {@see App\Services\Places\Discounts\DiscountCatalogSync}.
 *
 * @property int $id
 * @property string $external_id
 * @property string $issuer
 * @property string $card The label people see and filter by.
 * @property string $merchant
 * @property string $terms
 * @property int|null $percent
 * @property bool $up_to Whether `percent` is the best of several rates.
 * @property Carbon|null $starts_on
 * @property Carbon|null $ends_on
 * @property list<string> $departments
 * @property list<array{lat: float, lng: float}> $points
 * @property bool $points_incomplete
 *
 * @method static CardDiscountBuilder query()
 */
class CardDiscount extends Model
{
    protected $fillable = [
        'external_id', 'issuer', 'card', 'merchant', 'terms', 'percent', 'up_to',
        'starts_on', 'ends_on', 'departments', 'points', 'points_incomplete',
    ];

    protected function casts(): array
    {
        return [
            'percent' => 'integer',
            'up_to' => 'boolean',
            'starts_on' => 'date',
            'ends_on' => 'date',
            'departments' => 'array',
            'points' => 'array',
            'points_incomplete' => 'boolean',
        ];
    }

    /** @param Builder $query */
    public function newEloquentBuilder($query): CardDiscountBuilder
    {
        return new CardDiscountBuilder($query);
    }
}
