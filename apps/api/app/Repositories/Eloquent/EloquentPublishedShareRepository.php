<?php

namespace App\Repositories\Eloquent;

use App\Enums\ShareStatus;
use App\Models\Builders\PlaceQueryBuilder;
use App\Models\Share;
use App\Models\User;
use App\Repositories\Contracts\PublishedShareRepository;
use App\Support\PublishedBefore;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

final class EloquentPublishedShareRepository implements PublishedShareRepository
{
    public function newestFor(?User $viewer, array $hiddenAuthorIds, int $take, ?PublishedBefore $before = null): Collection
    {
        return $this->newest($this->visibleTo($viewer, $hiddenAuthorIds), $take, $before);
    }

    public function newestFollowedBy(User $viewer, array $hiddenAuthorIds, int $take, ?PublishedBefore $before = null): Collection
    {
        // The OR stays inside its own group, or every other rule here (status,
        // dismissals, blocks) would apply to one side of it only.
        $query = $this->visibleTo($viewer, $hiddenAuthorIds)->where(fn ($w) => $w
            ->whereIn('shares.user_id', fn ($f) => $f->select('followee_id')->from('follows')
                ->where('follower_user_id', $viewer->id)->where('followee_type', 'user'))
            ->orWhereIn('shares.source_post_id', fn ($p) => $p->select('source_posts.id')->from('source_posts')
                ->whereIn('source_posts.influencer_id', fn ($f) => $f->select('followee_id')->from('follows')
                    ->where('follower_user_id', $viewer->id)->where('followee_type', 'influencer'))));

        return $this->newest($query, $take, $before);
    }

    public function newestBy(User $author, int $take, ?PublishedBefore $before = null): Collection
    {
        return $this->newest($this->published(Share::query())->where('shares.user_id', $author->id), $take, $before);
    }

    public function loadPublishedCount(User $author): void
    {
        $author->loadCount(['shares as published_shares_count' => fn (Builder $q) => $this->published($q)]);
    }

    /**
     * What "published" means, for the lists and the counter alike.
     *
     * @param  Builder<Share>  $query
     * @return Builder<Share>
     */
    private function published(Builder $query): Builder
    {
        return $query
            ->where('status', ShareStatus::Published)
            ->whereNotNull('published_place_source_id')
            ->whereNotNull('published_at')
            ->whereHas('publishedPlaceSource.place', function ($q) {
                /** @var PlaceQueryBuilder $q */
                $q->publiclyVisible();
            });
    }

    /**
     * @param  list<int>  $hiddenAuthorIds
     * @return Builder<Share>
     */
    private function visibleTo(?User $viewer, array $hiddenAuthorIds): Builder
    {
        return $this->published(Share::query())
            ->when($viewer !== null, fn ($q) => $q->whereNotExists(fn ($sub) => $sub
                ->selectRaw('1')->from('feed_dismissals')
                ->whereColumn('feed_dismissals.share_id', 'shares.id')
                ->where('feed_dismissals.user_id', $viewer?->id)))
            ->when($hiddenAuthorIds !== [], fn ($q) => $q->whereNotIn('shares.user_id', $hiddenAuthorIds));
    }

    /**
     * @param  Builder<Share>  $query
     * @return Collection<int, Share>
     */
    private function newest(Builder $query, int $take, ?PublishedBefore $before): Collection
    {
        return $query
            ->with([
                'user',
                'sourcePost' => fn ($q) => $q->forCard(),
                'sourcePost.influencer',
                'sourcePost.mediaAssets' => fn ($q) => $q->thumbnails(),
                'publishedPlaceSource' => fn ($q) => $q->select(['id', 'place_id']),
                'publishedPlaceSource.place' => fn ($q) => $q->selectSummary(),
            ])
            ->when($before !== null, fn ($q) => $q->whereRaw(
                '(published_at, id) < (?::timestamptz, ?)',
                [$before?->publishedAt, $before?->shareId],
            ))
            ->orderByDesc('published_at')
            ->orderByDesc('id')
            ->limit($take)
            ->get();
    }
}
