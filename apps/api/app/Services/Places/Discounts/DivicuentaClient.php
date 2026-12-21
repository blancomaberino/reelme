<?php

namespace App\Services\Places\Discounts;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/** Reads Divicuenta's public list of card discounts. */
class DivicuentaClient
{
    /**
     * @return list<mixed> The items as sent, unchecked.
     *
     * @throws DiscountCatalogException
     */
    public function fetch(): array
    {
        $maxBytes = (int) config('places.card_discounts.catalog.max_bytes');

        try {
            $response = Http::timeout((int) config('places.card_discounts.catalog.timeout_seconds'))
                ->connectTimeout(10)
                ->withOptions([
                    'allow_redirects' => false,
                    // A compressed body would pass the limit below and then grow past it.
                    'decode_content' => false,
                    // Stops a body that keeps growing while it downloads, which the
                    // length check below would only see once it was all in memory.
                    'progress' => function (int $expected, int $received) use ($maxBytes): void {
                        if (max($expected, $received) > $maxBytes) {
                            throw new DiscountCatalogException('The discount list is larger than allowed.');
                        }
                    },
                ])
                ->acceptJson()
                ->get((string) config('places.card_discounts.catalog.url'));
        } catch (ConnectionException $e) {
            throw new DiscountCatalogException('Could not reach the discount list.', previous: $e);
        }

        if (! $response->successful()) {
            throw new DiscountCatalogException('The discount list answered HTTP '.$response->status().'.');
        }
        if (strlen($response->body()) > $maxBytes) {
            throw new DiscountCatalogException('The discount list is larger than allowed.');
        }

        $items = $response->json('discounts');
        if (! is_array($items) || ! array_is_list($items)) {
            throw new DiscountCatalogException('The discount list is not in the expected shape.');
        }
        if (count($items) > (int) config('places.card_discounts.catalog.max_items')) {
            throw new DiscountCatalogException('The discount list has more items than allowed.');
        }

        return $items;
    }
}
