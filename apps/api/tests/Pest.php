<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| Test Case
|--------------------------------------------------------------------------
| Feature tests boot the full application (Tests\TestCase) and run against a
| migrated Postgres database (RefreshDatabase) so citext/PostGIS behave as in
| production. Unit tests stay framework-free for speed.
*/
pest()->extend(TestCase::class)
    ->use(RefreshDatabase::class)
    ->in('Feature', 'Load');

require_once __DIR__.'/Helpers/AuthHelpers.php';
require_once __DIR__.'/Helpers/PipelineHelpers.php';
require_once __DIR__.'/Helpers/PipelineE2EHelpers.php';
require_once __DIR__.'/Helpers/ContractHelpers.php';
require_once __DIR__.'/Helpers/StripeWebhookHelpers.php';
require_once __DIR__.'/Helpers/TwoFactorHelpers.php';
require_once __DIR__.'/Helpers/PlaceOperatorHelpers.php';
require_once __DIR__.'/Helpers/OfferHelpers.php';
require_once __DIR__.'/Helpers/ReviewHelpers.php';
require_once __DIR__.'/Helpers/StructuralGuardHelpers.php';
require_once __DIR__.'/Helpers/DataAccessHelpers.php';
