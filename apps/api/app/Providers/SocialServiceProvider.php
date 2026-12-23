<?php

namespace App\Providers;

use App\Repositories\Contracts\FeedDismissalRepository;
use App\Repositories\Contracts\FollowRepository;
use App\Repositories\Contracts\PublishedShareRepository;
use App\Repositories\Contracts\UserBlockRepository;
use App\Repositories\Eloquent\EloquentFeedDismissalRepository;
use App\Repositories\Eloquent\EloquentFollowRepository;
use App\Repositories\Eloquent\EloquentPublishedShareRepository;
use App\Repositories\Eloquent\EloquentUserBlockRepository;
use Illuminate\Support\ServiceProvider;

/** Follows, blocks and the feed. */
class SocialServiceProvider extends ServiceProvider
{
    /** @var array<class-string, class-string> */
    public array $bindings = [
        FeedDismissalRepository::class => EloquentFeedDismissalRepository::class,
        FollowRepository::class => EloquentFollowRepository::class,
        PublishedShareRepository::class => EloquentPublishedShareRepository::class,
        UserBlockRepository::class => EloquentUserBlockRepository::class,
    ];
}
