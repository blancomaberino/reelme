<?php

namespace App\Repositories\Eloquent;

use App\Models\Tag;
use App\Repositories\Contracts\TagRepository;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

final class EloquentTagRepository implements TagRepository
{
    public function alphabetical(string $prefix, int $take, ?array $after = null): Collection
    {
        return $this->matching($prefix)
            ->when($after !== null, fn ($q) => $q->whereRaw('(slug, id) > (?, ?)', $after))
            ->orderBy('slug')
            ->orderBy('id')
            ->limit($take)
            ->get();
    }

    public function mostUsed(string $prefix, int $take, ?array $after = null): Collection
    {
        // Wrapped, so the count is a column the WHERE can use as well.
        return Tag::query()
            ->fromSub($this->matching($prefix), 'tags')
            ->when($after !== null, fn ($q) => $q->whereRaw('(places_count, id) < (?, ?)', $after))
            ->orderByDesc('places_count')
            ->orderByDesc('id')
            ->limit($take)
            ->get();
    }

    /** @return Builder<Tag> */
    private function matching(string $prefix): Builder
    {
        $query = Tag::query()->withCount(['places' => fn ($q) => $q->publiclyVisible()]);
        if ($prefix === '') {
            return $query;
        }

        $like = addcslashes(mb_strtolower($prefix), '%_\\').'%';

        return $query->where(fn ($w) => $w
            ->whereRaw("slug like ? escape '\\'", [$like])
            ->orWhereRaw("lower(name) like ? escape '\\'", [$like])
            // Translations too (ADR-084 #3): "informal" finds the tag stored as
            // "casual".
            ->orWhereRaw(
                "exists (select 1 from jsonb_each_text(coalesce(name_i18n, '{}'::jsonb)) e where lower(e.value) like ? escape '\\')",
                [$like],
            ));
    }
}
