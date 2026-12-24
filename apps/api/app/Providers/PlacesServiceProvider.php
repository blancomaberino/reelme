<?php

namespace App\Providers;

use App\Repositories\Contracts\CardDiscountRepository;
use App\Repositories\Contracts\GroupRepository;
use App\Repositories\Contracts\HiddenPlaceRepository;
use App\Repositories\Contracts\PaymentCardRepository;
use App\Repositories\Contracts\PlaceEditSuggestionRepository;
use App\Repositories\Contracts\PlaceListRepository;
use App\Repositories\Contracts\PlaceMapRepository;
use App\Repositories\Contracts\PlaceRepository;
use App\Repositories\Contracts\ReviewRepository;
use App\Repositories\Contracts\TagRepository;
use App\Repositories\Contracts\UserPlaceTagRepository;
use App\Repositories\Eloquent\EloquentCardDiscountRepository;
use App\Repositories\Eloquent\EloquentGroupRepository;
use App\Repositories\Eloquent\EloquentHiddenPlaceRepository;
use App\Repositories\Eloquent\EloquentPaymentCardRepository;
use App\Repositories\Eloquent\EloquentPlaceEditSuggestionRepository;
use App\Repositories\Eloquent\EloquentPlaceListRepository;
use App\Repositories\Eloquent\EloquentPlaceMapRepository;
use App\Repositories\Eloquent\EloquentPlaceRepository;
use App\Repositories\Eloquent\EloquentReviewRepository;
use App\Repositories\Eloquent\EloquentTagRepository;
use App\Repositories\Eloquent\EloquentUserPlaceTagRepository;
use App\Services\Places\Enrichment\BusinessEnricher;
use App\Services\Places\Enrichment\BusinessEnrichmentSource;
use App\Services\Places\Enrichment\GalleryBuilder;
use App\Services\Places\Enrichment\Sources\GoogleBusinessSource;
use App\Services\Places\Enrichment\Sources\ReviewsBusinessSource;
use App\Services\Places\Enrichment\Sources\TimezoneBusinessSource;
use App\Services\Places\Enrichment\Sources\WebsiteBusinessSource;
use App\Services\Places\PlaceEditor;
use Illuminate\Support\ServiceProvider;

/**
 * Wires the "enrich as business" pipeline (T-084): the ordered
 * {@see BusinessEnrichmentSource} drivers behind
 * a {@see BusinessEnricher}. Order is merge priority — Google (authoritative
 * contact/hours) first, then the business website (fills gaps: image, cuisine,
 * address), then the review refresh (no field patch). Tests can rebind with a
 * fixed source set.
 */
class PlacesServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(CardDiscountRepository::class, EloquentCardDiscountRepository::class);
        $this->app->bind(GroupRepository::class, EloquentGroupRepository::class);
        $this->app->bind(HiddenPlaceRepository::class, EloquentHiddenPlaceRepository::class);
        $this->app->bind(PaymentCardRepository::class, EloquentPaymentCardRepository::class);
        $this->app->bind(PlaceListRepository::class, EloquentPlaceListRepository::class);
        $this->app->bind(PlaceEditSuggestionRepository::class, EloquentPlaceEditSuggestionRepository::class);
        $this->app->bind(PlaceMapRepository::class, EloquentPlaceMapRepository::class);
        $this->app->bind(PlaceRepository::class, EloquentPlaceRepository::class);
        $this->app->bind(ReviewRepository::class, EloquentReviewRepository::class);
        $this->app->bind(TagRepository::class, EloquentTagRepository::class);
        $this->app->bind(UserPlaceTagRepository::class, EloquentUserPlaceTagRepository::class);

        $this->app->singleton(BusinessEnricher::class, function (): BusinessEnricher {
            return new BusinessEnricher(
                sources: [
                    $this->app->make(GoogleBusinessSource::class),
                    $this->app->make(WebsiteBusinessSource::class),
                    $this->app->make(ReviewsBusinessSource::class),
                    // Contributes only `timezone`, so its order among the others is
                    // immaterial — no field it writes is contested (T-155).
                    $this->app->make(TimezoneBusinessSource::class),
                ],
                editor: $this->app->make(PlaceEditor::class),
                gallery: $this->app->make(GalleryBuilder::class),
            );
        });
    }
}
