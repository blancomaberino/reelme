<?php

namespace App\Repositories\Eloquent;

use App\Models\Builders\PlaceQueryBuilder;
use App\Models\Place;
use App\Models\PlaceList;
use App\Models\PlaceListItem;
use App\Models\User;
use App\Repositories\Contracts\PlaceListRepository;
use App\Repositories\Contracts\UserBlockRepository;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class EloquentPlaceListRepository implements PlaceListRepository
{
    public function __construct(private readonly UserBlockRepository $blocks) {}

    public function publicOf(User $owner): Collection
    {
        return PlaceList::query()
            ->where('user_id', $owner->id)
            ->where('is_public', true)
            ->withCount('items')
            ->with('user')
            ->orderByDesc('updated_at')
            ->limit(100)
            ->get();
    }

    public function openTo(User $viewer, ?int $holding = null): Collection
    {
        return PlaceList::query()
            ->accessibleBy($viewer)
            ->withIndexCounts($this->blocks->idsBlockedEitherWay($viewer->id))
            ->when($holding !== null, fn ($q) => $q->withExists([
                'items as contains' => fn ($items) => $items->where('place_id', $holding),
            ]))
            ->orderByDesc('updated_at')
            ->get();
    }

    public function isOpenTo(PlaceList $list, User $user): bool
    {
        return $list->isOwnedBy($user)
            || ($list->is_group && $list->members()->where('user_id', $user->id)->exists());
    }

    public function findOpenTo(int $listId, User $user): ?PlaceList
    {
        return PlaceList::query()->whereKey($listId)->accessibleBy($user)->first();
    }

    public function findShared(string $publicSlug): ?PlaceList
    {
        return PlaceList::query()->where('public_slug', $publicSlug)->where('is_public', true)->first();
    }

    public function countedFor(PlaceList $list, User $viewer): PlaceList
    {
        // Only a group has other people to count.
        $invisible = $list->is_group ? $this->blocks->idsBlockedEitherWay($viewer->id) : [];

        return PlaceList::query()->withIndexCounts($invisible)->findOrFail($list->id);
    }

    public function countedWithOwner(PlaceList $list, User $viewer): PlaceList
    {
        return $this->countedFor($list, $viewer)->load('user');
    }

    public function start(User $owner, string $name, bool $isPublic = false, bool $isGroup = false): PlaceList
    {
        $list = new PlaceList(['name' => $name, 'is_public' => $isPublic]);
        $list->user_id = $owner->id;
        $list->is_group = $isGroup;
        $list->save();

        return $list;
    }

    public function edit(PlaceList $list, array $changes): void
    {
        $list->fill($changes)->save();
    }

    public function remove(PlaceList $list): void
    {
        $list->delete();
    }

    public function copyFor(User $owner, PlaceList $source): PlaceList
    {
        return DB::transaction(function () use ($owner, $source): PlaceList {
            $copy = $this->start($owner, $source->name);
            $now = now();

            PlaceListItem::query()->insertUsing(
                ['place_list_id', 'place_id', 'note', 'position', 'created_at', 'updated_at'],
                $source->items()
                    ->whereHas('place', function ($place): void {
                        /** @var PlaceQueryBuilder $place */
                        $place->publiclyVisible();
                    })
                    ->selectRaw(
                        '?::bigint, place_id, note, row_number() over (order by position, id) - 1, ?::timestamp, ?::timestamp',
                        [$copy->id, $now, $now],
                    )
                    ->getQuery(),
            );

            return $copy;
        });
    }

    public function addPlace(PlaceList $list, Place $place, User $by, ?string $note): bool
    {
        $item = $list->items()->firstOrCreate(['place_id' => $place->id], fn (): array => [
            'note' => $note,
            'position' => (int) $list->items()->max('position') + 1,
            'added_by_user_id' => $list->is_group ? $by->id : null,
        ]);
        $list->touch();

        return $item->wasRecentlyCreated;
    }

    public function takeOutPlace(PlaceList $list, Place $place): void
    {
        $list->items()->where('place_id', $place->id)->delete();
        $list->touch();
    }

    public function loadForOwner(PlaceList $list): PlaceList
    {
        return $this->loadPlaces($list, onlyVisible: false);
    }

    public function loadForSharing(PlaceList $list): PlaceList
    {
        $this->loadPlaces($list, onlyVisible: true);

        // A place left out above came back as null.
        return $list->setRelation('items', $list->items->filter(fn (PlaceListItem $item) => $item->place !== null)->values());
    }

    private function loadPlaces(PlaceList $list, bool $onlyVisible): PlaceList
    {
        return $list->load([
            'user',
            'items' => fn ($q) => $q->orderBy('position')->orderBy('id'),
            'items.place' => fn ($q) => $q->when($onlyVisible, fn ($places) => $places->publiclyVisible())->selectSummary(),
        ]);
    }
}
