<?php

namespace App\Repositories\Contracts;

use App\Models\Tag;
use Illuminate\Support\Collection;

/**
 * The public tags. Each comes with `places_count`, the places people can see that
 * carry it. `$prefix` is matched as typed against the slug, the name and its
 * translations; an empty one matches every tag.
 */
interface TagRepository
{
    /**
     * By slug, then id.
     *
     * @param  array{0: string, 1: int}|null  $after  slug and id of the last one seen
     * @return Collection<int, Tag>
     */
    public function alphabetical(string $prefix, int $take, ?array $after = null): Collection;

    /**
     * Most used first, then newest.
     *
     * @param  array{0: int, 1: int}|null  $after  count and id of the last one seen
     * @return Collection<int, Tag>
     */
    public function mostUsed(string $prefix, int $take, ?array $after = null): Collection;
}
