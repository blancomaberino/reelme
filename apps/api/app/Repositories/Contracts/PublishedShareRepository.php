<?php

namespace App\Repositories\Contracts;

use App\Models\Share;
use App\Models\User;
use App\Support\PublishedBefore;
use Illuminate\Support\Collection;

/**
 * Shares the public can see: published, dated, and of a place still visible.
 * Every list is newest first and loaded for a feed card.
 */
interface PublishedShareRepository
{
    /**
     * Everyone's shares, minus what the viewer dismissed and the hidden authors'.
     * A guest (null) has dismissed nothing.
     *
     * @param  list<int>  $hiddenAuthorIds
     * @return Collection<int, Share>
     */
    public function newestFor(?User $viewer, array $hiddenAuthorIds, int $take, ?PublishedBefore $before = null): Collection;

    /**
     * The same, narrowed to shares by users the viewer follows or crediting
     * influencers they follow.
     *
     * @param  list<int>  $hiddenAuthorIds
     * @return Collection<int, Share>
     */
    public function newestFollowedBy(User $viewer, array $hiddenAuthorIds, int $take, ?PublishedBefore $before = null): Collection;

    /** @return Collection<int, Share> */
    public function newestBy(User $author, int $take, ?PublishedBefore $before = null): Collection;

    /** Set `published_shares_count` on the author: how many shares `newestBy` can reach. */
    public function loadPublishedCount(User $author): void;
}
