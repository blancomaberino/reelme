<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\ApiResponse;
use App\Http\Controllers\Controller;
use App\Http\Requests\PlaceListRequest;
use App\Http\Requests\PublicListShowRequest;
use App\Http\Resources\PlaceListDetailResource;
use App\Http\Resources\PlaceListResource;
use App\Models\Builders\PlaceQueryBuilder;
use App\Models\HiddenPlace;
use App\Models\Place;
use App\Models\PlaceList;
use App\Services\Lists\GroupMembership;
use App\Services\Lists\GroupRoster;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Place collections (T-062): the caller's own, and the groups they belong to. A
 * list they cannot open 404s (never 403 — no existence oracle). Members read a
 * group and change its places; renaming and deleting it are the owner's. The
 * public share read lives in T-063; who is in a group, in {@see GroupController}.
 */
class PlaceListController extends Controller
{
    public function __construct(private readonly GroupMembership $groups) {}

    public function index(Request $request): JsonResponse
    {
        // `?contains={placeId}` flags which lists already hold a place — powers
        // the mobile "save to list" picker without N per-list fetches.
        $placeId = $request->integer('contains');

        $lists = PlaceList::query()
            ->accessibleBy($request->user())
            ->withIndexCounts($request->user())
            ->when($placeId > 0, fn ($q) => $q->withExists([
                'items as contains' => fn ($sub) => $sub->where('place_id', $placeId),
            ]))
            ->orderByDesc('updated_at')
            ->get();

        return ApiResponse::collection(PlaceListResource::collection($lists));
    }

    public function store(PlaceListRequest $request): JsonResponse
    {
        $list = new PlaceList($request->safe()->only(['name', 'is_public']));
        $list->user_id = (int) $request->user()->id;
        $list->is_group = $request->boolean('is_group');
        $list->save();

        return ApiResponse::item(new PlaceListResource($list->countedFor($request->user())), [], 201);
    }

    public function show(Request $request, PlaceList $list): JsonResponse
    {
        $this->assertAccess($request, $list);

        return ApiResponse::item($this->detail($request, $list));
    }

    public function update(PlaceListRequest $request, PlaceList $list): JsonResponse
    {
        // Ownership is checked in PlaceListRequest::authorize().
        $this->manage($request, $list, fn (PlaceList $list) => $list
            ->fill($request->safe()->only(['name', 'is_public']))->save());

        return ApiResponse::item(new PlaceListResource($list->countedFor($request->user())));
    }

    public function destroy(Request $request, PlaceList $list): JsonResponse
    {
        $this->assertOwner($request, $list);
        $this->manage($request, $list, fn (PlaceList $list) => $list->delete());

        return ApiResponse::noContent();
    }

    /** Add a place to the list (idempotent). */
    public function addPlace(Request $request, PlaceList $list, Place $place): JsonResponse
    {
        $this->assertAccess($request, $list);
        $request->validate(['note' => ['nullable', 'string', 'max:280']]);
        // What goes into a group is shown to other people, so it must be a place
        // they could have found themselves.
        abort_if($list->is_group && ! $place->isPubliclyVisible(), 404);

        $note = $request->string('note')->trim()->value();
        $item = $this->change($request, $list, fn (PlaceList $list) => $list->items()->firstOrCreate(
            ['place_id' => $place->id],
            [
                'note' => $note !== '' ? $note : null,
                'position' => (int) $list->items()->max('position') + 1,
                'added_by_user_id' => $list->is_group ? $request->user()->id : null,
            ],
        ));
        $list->touch();

        // Saving a place is a "re-add" — un-hide it from my map (T-071) if I'd
        // previously removed it. A group's places are not on my map to begin with.
        if (! $list->is_group) {
            HiddenPlace::where('user_id', $request->user()->id)->where('place_id', $place->id)->delete();
        }

        return ApiResponse::item($this->detail($request, $list), [], $item->wasRecentlyCreated ? 201 : 200);
    }

    /** Remove a place from the list. */
    public function removePlace(Request $request, PlaceList $list, Place $place): JsonResponse
    {
        $this->assertAccess($request, $list);
        $this->change($request, $list, fn (PlaceList $list) => $list->items()->where('place_id', $place->id)->delete());
        $list->touch();

        // If this was the last list holding a sourceless saved place, it is now
        // an orphaned ghost pin — tombstone it so it leaves the map (T-073).
        $place->tombstoneIfOrphaned();

        return ApiResponse::item($this->detail($request, $list));
    }

    /**
     * Public read of a shared list (T-063), bound by `public_slug`. The privacy
     * gate is in PublicListShowRequest::authorize() (private → 404, no oracle).
     * Only publicly-visible places are exposed — a hidden/merged place a user
     * saved never leaks through someone else's shared list.
     */
    public function publicShow(PublicListShowRequest $request, PlaceList $list): JsonResponse
    {
        return ApiResponse::item(new PlaceListDetailResource($this->loadWithVisiblePlaces($list)));
    }

    /**
     * Clone a public list into the caller's own lists (T-063). The source is
     * addressed by its `public_slug`; a private/missing source 404s (no oracle).
     * The copy is private (no public_slug) and carries only visible places.
     */
    public function copy(Request $request, string $slug): JsonResponse
    {
        $source = PlaceList::query()
            ->where('public_slug', $slug)
            ->where('is_public', true)
            ->first();
        abort_if($source === null, 404);

        $list = new PlaceList(['name' => $source->name]);
        $list->user_id = (int) $request->user()->id;
        $list->save();

        // Preserve order; skip any place that isn't publicly visible.
        $position = 0;
        $source->items()
            ->whereHas('place', function ($q): void {
                /** @var PlaceQueryBuilder $q */
                $q->publiclyVisible();
            })
            ->orderBy('position')->orderBy('id')
            ->each(function ($item) use ($list, &$position): void {
                $list->items()->create([
                    'place_id' => $item->place_id,
                    'note' => $item->note,
                    'position' => $position++,
                ]);
            });
        $list->touch();

        return ApiResponse::item($this->detail($request, $list), [], 201);
    }

    /** A list not owned by the caller is indistinguishable from a missing one. */
    private function assertOwner(Request $request, PlaceList $list): void
    {
        abort_unless($list->isOwnedBy($request->user()), 404);
    }

    /** The caller's own list, or a group they are in. Same 404 otherwise. */
    private function assertAccess(Request $request, PlaceList $list): void
    {
        abort_unless($list->isAccessibleBy($request->user()), 404);
    }

    /**
     * Change which places a list holds. A group has several writers, so its row is
     * locked and the caller's place in it checked again. The answer is built from
     * `$list`, so it takes on what was read there: the owner may have changed.
     *
     * @template T
     *
     * @param  Closure(PlaceList): T  $work
     * @return T
     */
    private function change(Request $request, PlaceList $list, Closure $work): mixed
    {
        if (! $list->is_group) {
            return $work($list);
        }

        return $this->groups->contribute($list, $request->user(), function (PlaceList $group) use ($list, $work): mixed {
            $list->setRawAttributes($group->getAttributes(), sync: true);

            return $work($group);
        });
    }

    /**
     * Rename or delete a list. A group can change owner under a request, so there
     * its row is locked and the ownership checked again.
     *
     * @template T
     *
     * @param  Closure(PlaceList): T  $work
     * @return T
     */
    private function manage(Request $request, PlaceList $list, Closure $work): mixed
    {
        return $list->is_group ? $this->groups->administer($list, $request->user(), $work) : $work($list);
    }

    /**
     * A list as its reader sees it. A group is read by several people, so it gets
     * the public read's place filter plus its roster.
     */
    private function detail(Request $request, PlaceList $list): PlaceListDetailResource
    {
        return $list->is_group
            ? new PlaceListDetailResource($this->loadWithVisiblePlaces($list), GroupRoster::for($list, $request->user()))
            : new PlaceListDetailResource($this->loadWithPlaces($list));
    }

    /** Load the list's items + each place with lat/lng, ordered by position. */
    private function loadWithPlaces(PlaceList $list): PlaceList
    {
        return $list->load([
            'user',
            'items' => fn ($q) => $q->orderBy('position')->orderBy('id'),
            'items.place' => fn ($q) => $q->select('places.*')
                ->selectRaw('ST_Y(location::geometry) AS lat, ST_X(location::geometry) AS lng'),
        ]);
    }

    /**
     * Like loadWithPlaces, but constrains the eager-loaded place to publicly
     * visible ones — an item whose place is hidden/merged resolves to a null
     * place and is then dropped, so the public read never exposes it.
     */
    private function loadWithVisiblePlaces(PlaceList $list): PlaceList
    {
        $list->load([
            'user',
            'items' => fn ($q) => $q->orderBy('position')->orderBy('id'),
            'items.place' => fn ($q) => $q->publiclyVisible()->select('places.*')
                ->selectRaw('ST_Y(location::geometry) AS lat, ST_X(location::geometry) AS lng'),
        ]);
        $list->setRelation('items', $list->items->filter(fn ($item) => $item->place !== null)->values());

        return $list;
    }
}
