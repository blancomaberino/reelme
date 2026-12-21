<?php

namespace App\Services\Feed;

use App\Enums\ShareStatus;
use App\Models\Builders\PlaceQueryBuilder;
use App\Models\Share;
use App\Support\KeysetCursor;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Reverse-chronological published-share pagination (T-034/T-036): the global
 * feed and the profile share lists are the same query with an extra
 * constraint. Keyset on (published_at, id) with the strict timestamp shape
 * check (the key binds into a ?::timestamptz cast and must never 500).
 */
class PublishedShareFeed
{
    /**
     * @param  (Closure(Builder<Share>): mixed)|null  $constrain
     * @return array{items: Collection<int, Share>, next_cursor: string|null}
     */
    public function paginate(string $sortTag, ?string $cursor, int $limit, ?Closure $constrain = null): array
    {
        $keys = KeysetCursor::decode($cursor, $sortTag, 2);

        $query = Share::query()
            ->where('status', ShareStatus::Published)
            ->whereNotNull('published_place_source_id')
            ->whereNotNull('published_at')
            ->whereHas('publishedPlaceSource.place', function ($q) {
                /** @var PlaceQueryBuilder $q */
                $q->publiclyVisible();
            })
            ->with([
                'user',
                'sourcePost' => fn ($q) => $q->forCard(),
                'sourcePost.influencer',
                'sourcePost.mediaAssets' => fn ($q) => $q->thumbnails(),
                'publishedPlaceSource' => fn ($q) => $q->select(['id', 'place_id']),
                'publishedPlaceSource.place' => fn ($q) => $q->selectSummary(),
            ])
            ->orderByDesc('published_at')
            ->orderByDesc('id');

        if ($constrain !== null) {
            $constrain($query);
        }

        if ($keys !== null) {
            $ts = KeysetCursor::timestampKey($keys[0]);
            $query->whereRaw('(published_at, id) < (?::timestamptz, ?)', [$ts, KeysetCursor::intKey($keys[1])]);
        }

        $rows = $query->limit($limit + 1)->get();
        $hasMore = $rows->count() > $limit;
        $page = $rows->take($limit)->values();
        $last = $page->last();

        return [
            'items' => $page,
            'next_cursor' => ($hasMore && $last !== null)
                ? KeysetCursor::encode($sortTag, [
                    $last->published_at?->setTimezone('UTC')->format('Y-m-d H:i:s.u') ?? '',
                    $last->id,
                ])
                : null,
        ];
    }
}
