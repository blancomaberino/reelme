<?php

namespace App\Repositories\Contracts;

use App\Models\Tag;
use App\Support\AfterSlug;
use App\Support\BelowCount;
use Illuminate\Support\Collection;

/**
 * The public tags. Each comes with `places_count`, the places people can see that
 * carry it. `$prefix` is how the slug, the name or a translation starts: case is
 * ignored and `%`, `_` and `\` are plain characters. An empty one matches every tag.
 */
interface TagRepository
{
    /**
     * By slug, then id.
     *
     * @return Collection<int, Tag>
     */
    public function alphabetical(string $prefix, int $take, ?AfterSlug $after = null): Collection;

    /**
     * Most used first, then newest.
     *
     * @return Collection<int, Tag>
     */
    public function mostUsed(string $prefix, int $take, ?BelowCount $below = null): Collection;
}
