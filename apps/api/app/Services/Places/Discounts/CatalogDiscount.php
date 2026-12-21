<?php

namespace App\Services\Places\Discounts;

/** One discount read from Divicuenta's list, already checked. */
final readonly class CatalogDiscount
{
    /**
     * @param  list<string>  $departments
     * @param  list<array{lat: float, lng: float}>  $points
     */
    public function __construct(
        public string $externalId,
        public string $issuer,
        public string $card,
        public string $merchant,
        public string $terms,
        public ?int $percent,
        public bool $upTo,
        public ?string $startsOn,
        public ?string $endsOn,
        public array $departments,
        public array $points,
        public bool $pointsIncomplete,
    ) {}

    /** @return array<string, mixed> As stored; jsonb is encoded here because an upsert skips the model's casts. */
    public function toRow(): array
    {
        return [
            'external_id' => $this->externalId,
            'issuer' => $this->issuer,
            'card' => $this->card,
            'merchant' => $this->merchant,
            'terms' => $this->terms,
            'percent' => $this->percent,
            'up_to' => $this->upTo,
            'starts_on' => $this->startsOn,
            'ends_on' => $this->endsOn,
            'departments' => json_encode($this->departments, JSON_THROW_ON_ERROR),
            'points' => json_encode($this->points, JSON_THROW_ON_ERROR),
            'points_incomplete' => $this->pointsIncomplete,
        ];
    }
}
