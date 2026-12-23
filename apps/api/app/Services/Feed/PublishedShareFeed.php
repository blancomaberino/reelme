<?php

namespace App\Services\Feed;

use App\Models\Share;
use App\Models\User;
use App\Repositories\Contracts\PublishedShareRepository;
use App\Services\Moderation\BlockUsers;
use App\Support\KeysetCursor;
use App\Support\KeysetPage;
use App\Support\PublishedBefore;
use Closure;
use Illuminate\Support\Collection;

/**
 * Reverse-chronological published-share pages (T-034/T-036): the global feed,
 * the following feed and a profile's shares.
 *
 * Both feeds drop blocked accounts in EITHER direction (T-054), `global` as well
 * as `following`: the abusive account somebody blocked is not usually one they
 * followed, so filtering only the following feed would leave the content exactly
 * where they see it.
 */
class PublishedShareFeed
{
    public function __construct(
        private readonly PublishedShareRepository $shares,
        private readonly BlockUsers $blocks,
    ) {}

    /** @return KeysetPage<Share> */
    public function everyone(?User $viewer, ?string $cursor, int $limit): KeysetPage
    {
        $hidden = $this->blocks->invisibleTo($viewer?->id);

        return $this->page('feed', $cursor, $limit, fn (int $take, ?PublishedBefore $before) => $this->shares->newestFor($viewer, $hidden, $take, $before));
    }

    /** @return KeysetPage<Share> */
    public function following(User $viewer, ?string $cursor, int $limit): KeysetPage
    {
        $hidden = $this->blocks->invisibleTo($viewer->id);

        return $this->page('feed', $cursor, $limit, fn (int $take, ?PublishedBefore $before) => $this->shares->newestFollowedBy($viewer, $hidden, $take, $before));
    }

    /** @return KeysetPage<Share> */
    public function by(User $author, ?string $cursor, int $limit): KeysetPage
    {
        return $this->page('profile-shares', $cursor, $limit, fn (int $take, ?PublishedBefore $before) => $this->shares->newestBy($author, $take, $before));
    }

    /**
     * @param  Closure(int, PublishedBefore|null): Collection<int, Share>  $rows
     * @return KeysetPage<Share>
     */
    private function page(string $namespace, ?string $cursor, int $limit, Closure $rows): KeysetPage
    {
        $before = PublishedBefore::fromKeys(KeysetCursor::decode($cursor, $namespace, 2));

        return KeysetPage::fetch(
            $limit,
            $namespace,
            fn (Share $last) => [$last->published_at?->setTimezone('UTC')->format('Y-m-d H:i:s.u') ?? '', $last->id],
            fn (int $take) => $rows($take, $before),
        );
    }
}
