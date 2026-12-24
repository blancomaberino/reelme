<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\ApiResponse;
use App\Http\Controllers\Controller;
use App\Http\Requests\PlaceListRequest;
use App\Http\Requests\PublicListShowRequest;
use App\Http\Resources\PlaceListDetailResource;
use App\Http\Resources\PlaceListResource;
use App\Models\Place;
use App\Models\PlaceList;
use App\Repositories\Contracts\HiddenPlaceRepository;
use App\Repositories\Contracts\PlaceListRepository;
use App\Services\Lists\GroupMembership;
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
    public function __construct(
        private readonly GroupMembership $groups,
        private readonly PlaceListRepository $lists,
        private readonly HiddenPlaceRepository $hidden,
    ) {}

    public function index(Request $request): JsonResponse
    {
        // `?contains={placeId}` flags which lists already hold a place — powers
        // the mobile "save to list" picker without N per-list fetches.
        $placeId = $request->integer('contains');

        return ApiResponse::collection(PlaceListResource::collection(
            $this->lists->openTo($request->user(), holding: $placeId > 0 ? $placeId : null),
        ));
    }

    public function store(PlaceListRequest $request): JsonResponse
    {
        $list = $this->lists->start(
            $request->user(),
            $request->validated('name'),
            isPublic: $request->boolean('is_public'),
            isGroup: $request->boolean('is_group'),
        );

        return ApiResponse::item(new PlaceListResource($this->lists->countedFor($list, $request->user())), [], 201);
    }

    public function show(Request $request, PlaceList $list): JsonResponse
    {
        $this->assertAccess($request, $list);

        return ApiResponse::item($this->detail($request, $list));
    }

    public function update(PlaceListRequest $request, PlaceList $list): JsonResponse
    {
        // Ownership is checked in PlaceListRequest::authorize().
        $this->manage($request, $list, fn (PlaceList $list) => $this->lists
            ->edit($list, $request->safe()->only(['name', 'is_public'])));

        return ApiResponse::item(new PlaceListResource($this->lists->countedFor($list, $request->user())));
    }

    public function destroy(Request $request, PlaceList $list): JsonResponse
    {
        $this->assertOwner($request, $list);
        $this->manage($request, $list, fn (PlaceList $list) => $this->lists->remove($list));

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
        $added = $this->change($request, $list, fn (PlaceList $list) => $this->lists
            ->addPlace($list, $place, $request->user(), $note !== '' ? $note : null));

        // Saving a place is a "re-add" — un-hide it from my map (T-071) if I'd
        // previously removed it. A group's places are not on my map to begin with.
        if (! $list->is_group) {
            $this->hidden->unhide($request->user()->id, [$place->id]);
        }

        return ApiResponse::item($this->detail($request, $list), [], $added ? 201 : 200);
    }

    /** Remove a place from the list. */
    public function removePlace(Request $request, PlaceList $list, Place $place): JsonResponse
    {
        $this->assertAccess($request, $list);
        $this->change($request, $list, fn (PlaceList $list) => $this->lists->takeOutPlace($list, $place));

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
        return ApiResponse::item(new PlaceListDetailResource($this->lists->loadForSharing($list)));
    }

    /**
     * Clone a public list into the caller's own lists (T-063). The source is
     * addressed by its `public_slug`; a private/missing source 404s (no oracle).
     * The copy is private (no public_slug) and carries only visible places.
     */
    public function copy(Request $request, string $slug): JsonResponse
    {
        $source = $this->lists->findShared($slug);
        abort_if($source === null, 404);
        $list = $this->lists->copyFor($request->user(), $source);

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
        abort_unless($this->lists->isOpenTo($list, $request->user()), 404);
    }

    /**
     * Change which places a list holds. A group has several writers, so its row is
     * locked and the caller's place in it checked again.
     *
     * @template T
     *
     * @param  Closure(PlaceList): T  $work
     * @return T
     */
    private function change(Request $request, PlaceList $list, Closure $work): mixed
    {
        return $list->is_group ? $this->groups->contribute($list, $request->user(), $work) : $work($list);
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
            ? new PlaceListDetailResource($this->lists->loadForSharing($list), $this->groups->rosterFor($list, $request->user()))
            : new PlaceListDetailResource($this->lists->loadForOwner($list));
    }
}
