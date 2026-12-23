<?php

use App\Providers\AiServiceProvider;
use App\Providers\AppServiceProvider;
use App\Providers\Filament\AdminPanelProvider;
use App\Providers\GeoServiceProvider;
use App\Providers\HorizonServiceProvider;
use App\Providers\IngestionServiceProvider;
use App\Providers\ObservabilityServiceProvider;
use App\Providers\PaymentsServiceProvider;
use App\Providers\PlacesServiceProvider;
use App\Providers\ReviewsServiceProvider;
use App\Providers\SocialServiceProvider;
use App\Providers\TranscriptionServiceProvider;

return [
    AiServiceProvider::class,
    AppServiceProvider::class,
    AdminPanelProvider::class,
    GeoServiceProvider::class,
    HorizonServiceProvider::class,
    IngestionServiceProvider::class,
    ObservabilityServiceProvider::class,
    PaymentsServiceProvider::class,
    PlacesServiceProvider::class,
    ReviewsServiceProvider::class,
    SocialServiceProvider::class,
    TranscriptionServiceProvider::class,
];
