<?php

namespace App\Repositories\Eloquent;

use App\Models\Place;
use App\Models\Tag;
use App\Models\User;
use App\Repositories\Contracts\TagRepository;
use App\Support\AfterSlug;
use App\Support\BelowCount;
use App\Support\Places\PlaceScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

final class EloquentTagRepository implements TagRepository
{
    public function alphabetical(string $prefix, int $take, ?AfterSlug $after = null): Collection
    {
        return $this->startingWith($prefix)
            ->withCount(['places' => fn ($q) => $q->publiclyVisible()])
            ->when($after !== null, fn ($q) => $q->whereRaw('(slug, id) > (?, ?)', [$after->slug, $after->id]))
            ->orderBy('slug')
            ->orderBy('id')
            ->limit($take)
            ->get();
    }

    public function mostUsed(string $prefix, int $take, ?BelowCount $below = null): Collection
    {
        // The order needs every matching tag's count, so they are counted together
        // in one pass instead of once per tag.
        $used = Place::query()
            ->publiclyVisible()
            ->join('place_tag', 'place_tag.place_id', '=', 'places.id')
            ->when($prefix !== '', fn ($q) => $q->whereIn('place_tag.tag_id', $this->startingWith($prefix)->select('id')))
            ->groupBy('place_tag.tag_id')
            ->select('place_tag.tag_id')
            ->selectRaw('count(*) as places');

        return $this->startingWith($prefix)
            ->leftJoinSub($used, 'used', 'used.tag_id', '=', 'tags.id')
            ->select('tags.*')
            ->selectRaw('coalesce(used.places, 0) as places_count')
            ->when($below !== null, fn ($q) => $q->whereRaw(
                '(coalesce(used.places, 0), tags.id) < (?, ?)',
                [$below->count, $below->id],
            ))
            ->orderByDesc('places_count')
            ->orderByDesc('tags.id')
            ->limit($take)
            ->get();
    }

    public function inCollectionOf(User $user): Collection
    {
        return Tag::query()
            ->join('place_tag', 'place_tag.tag_id', '=', 'tags.id')
            ->whereIn('place_tag.place_id', Place::query()->within(PlaceScope::mine($user))->select('places.id'))
            ->groupBy('tags.slug')
            ->select('tags.slug')
            // Any one of the twins will do, but always the same one.
            ->selectRaw('min(tags.id) as id')
            ->selectRaw('min(tags.name) as name')
            ->selectRaw('min(tags.name_i18n::text) as name_i18n')
            ->selectRaw('min(tags.kind) as kind')
            ->selectRaw('count(distinct place_tag.place_id) as places_count')
            ->orderByDesc('places_count')
            ->orderBy('tags.slug')
            ->get();
    }

    /** @return Builder<Tag> */
    private function startingWith(string $prefix): Builder
    {
        if ($prefix === '') {
            return Tag::query();
        }

        $like = addcslashes(mb_strtolower($prefix), '%_\\').'%';

        return Tag::query()->where(fn ($w) => $w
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
