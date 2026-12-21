<?php

namespace App\Console\Commands;

use App\Services\Places\Discounts\DiscountCatalogException;
use App\Services\Places\Discounts\DiscountCatalogSync;
use Illuminate\Console\Command;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Log;

/** Reads Divicuenta's card discounts and assigns them to the places they apply at. */
class SyncCardDiscounts extends Command
{
    protected $signature = 'reelmap:discounts:sync {--force : Take the list even when much of it is missing}';

    protected $description = 'Import the card discounts from Divicuenta and match them to places in Uruguay';

    public function handle(DiscountCatalogSync $sync): int
    {
        if (! (bool) config('places.card_discounts.catalog.enabled')) {
            $this->info('The discount list is turned off.');

            return self::SUCCESS;
        }

        try {
            $result = $sync->run((bool) $this->option('force'));
        } catch (DiscountCatalogException $e) {
            Log::warning('discounts.sync_refused', ['reason' => $e->getMessage()]);
            $this->error($e->getMessage().' The stored discounts were kept.');

            return self::FAILURE;
        } catch (QueryException $e) {
            // Its message carries every bound value, which here is the whole list.
            Log::error('discounts.sync_query_failed', ['sqlstate' => $e->getCode()]);
            $this->error("The database refused the discounts (SQLSTATE {$e->getCode()}). The stored ones were kept.");

            return self::FAILURE;
        }

        Log::info('discounts.synced', $result);
        $this->info("{$result['discounts']} discounts ({$result['dropped']} dropped); {$result['assigned']} of {$result['places']} places have one.");

        return self::SUCCESS;
    }
}
