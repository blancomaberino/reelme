<?php

namespace App\Services\Places\Discounts;

use App\Repositories\Contracts\CardDiscountRepository;

/** Brings the stored discounts, and the places each applies at, up to date with Divicuenta. */
class DiscountCatalogSync
{
    /** An issuer with fewer discounts than this can lose most of them on an ordinary day. */
    private const SMALL_ISSUER = 10;

    public function __construct(
        private readonly DivicuentaClient $client,
        private readonly CatalogItemParser $parser,
        private readonly CardDiscountRepository $discounts,
        private readonly CardDiscountMatcher $matcher,
    ) {}

    /**
     * @param  bool  $force  take the list even when much of it is missing
     * @return array{discounts: int, dropped: int, places: int, assigned: int}
     *
     * @throws DiscountCatalogException when the list cannot be read or does not look whole
     */
    public function run(bool $force = false): array
    {
        $items = array_filter($this->client->fetch(), $this->parser->isGastronomy(...));

        $read = [];
        foreach ($items as $item) {
            $discount = $this->parser->parse($item);
            if ($discount !== null) {
                $read[$discount->externalId] = $discount;
            }
        }
        $read = array_values($read);

        // Never, not even forced: an empty list is what a broken source looks like.
        if ($read === []) {
            throw new DiscountCatalogException('The discount list has no usable discounts.');
        }
        if (! $force) {
            $this->assertWhole($read);
        }

        return ['discounts' => count($read), 'dropped' => count($items) - count($read)]
            + $this->discounts->replaceCatalog($read, $this->matcher->match(...));
    }

    /**
     * Per issuer, because the list is itself read from each bank's site: when one of
     * those breaks the total barely moves. And the ones with a point apart, because
     * losing the points would silently turn every match into the looser kind.
     *
     * @param  non-empty-list<CatalogDiscount>  $read
     */
    private function assertWhole(array $read): void
    {
        $stored = $this->discounts->catalogCounts();
        $ratio = (float) config('places.card_discounts.catalog.min_ratio');
        $issuers = array_count_values(array_map(fn (CatalogDiscount $d) => $d->issuer, $read));

        foreach ($stored['issuers'] as $issuer => $count) {
            if ($count >= self::SMALL_ISSUER && ($issuers[$issuer] ?? 0) < $count * $ratio) {
                throw new DiscountCatalogException(sprintf(
                    'Only %d of the %d stored discounts of %s are in the list.', $issuers[$issuer] ?? 0, $count, $issuer,
                ));
            }
        }

        $located = count(array_filter($read, fn (CatalogDiscount $d) => $d->points !== []));
        if ($stored['located'] >= self::SMALL_ISSUER && $located < $stored['located'] * $ratio) {
            throw new DiscountCatalogException(sprintf(
                'Only %d discounts say where their shops are; %d did.', $located, $stored['located'],
            ));
        }
    }
}
