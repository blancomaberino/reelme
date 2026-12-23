<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\ApiResponse;
use App\Http\Controllers\Api\V1\Concerns\PaginatesPlaces;
use App\Http\Controllers\Controller;
use App\Http\Requests\ProfileMapRequest;
use App\Http\Requests\ProfilePlacesRequest;
use App\Http\Requests\ProfileShowRequest;
use App\Http\Resources\FeedItemResource;
use App\Http\Resources\FollowResource;
use App\Http\Resources\PlaceListResource;
use App\Http\Resources\PublicUserResource;
use App\Http\Resources\UserSummaryResource;
use App\Models\Follow;
use App\Models\User;
use App\Repositories\Contracts\FollowRepository;
use App\Repositories\Contracts\PlaceListRepository;
use App\Repositories\Contracts\PlaceRepository;
use App\Repositories\Contracts\PublishedShareRepository;
use App\Services\Feed\PublishedShareFeed;
use App\Services\Map\MapViewport;
use App\Support\KeysetPage;
use App\Support\Places\PlaceFilters;
use App\Support\Places\PlaceOrder;
use App\Support\Places\PlaceScope;
use App\Support\Profiles\ProfileVisibility;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

/**
 * Public user profiles (T-036, 03 §2.9). Only published content is exposed;
 * a private (`is_public = false`) profile 404s for everyone but its owner —
 * never 403, which would leak existence. The share list is the same
 * published-share feed constrained to the subject.
 */
class ProfileController extends Controller
{
    use PaginatesPlaces;

    public function __construct(
        private readonly FollowRepository $follows,
        private readonly PublishedShareRepository $shares,
        private readonly PlaceListRepository $lists,
        private readonly PlaceRepository $places,
    ) {}

    public function show(ProfileShowRequest $request, User $user, PublishedShareFeed $feed): JsonResponse
    {
        $this->assertViewable($request, $user);

        $shares = $feed->by($user, $request->validated('cursor'), $request->limit());
        $this->shares->loadPublishedCount($user);

        // Viewer-relative state (demo follow button / mobile): outside the
        // contract-pinned profile object on purpose.
        $viewer = $request->user('sanctum');
        $follow = $viewer === null ? null : $this->follows->edgeBetween($viewer, $user);

        return ApiResponse::page(
            [
                'profile' => new PublicUserResource($user),
                'shares' => FeedItemResource::collection($shares->items),
            ],
            $shares,
            [
                'viewer' => [
                    'following' => $follow !== null,
                    'follow_id' => $follow !== null ? (string) $follow->id : null,
                ],
            ],
        );
    }

    /**
     * The user's public map: places evidenced by their PUBLISHED shares only —
     * same pin/cluster shape as GET /map/places.
     */
    public function map(ProfileMapRequest $request, User $user, MapViewport $viewport): JsonResponse
    {
        $this->assertViewable($request, $user);

        return $viewport->respond($request, PlaceScope::publishedBy($user));
    }

    /**
     * The user's public places as a filterable list (T-071) — the list view of
     * their map. Same subject constraint as {@see map()} (places evidenced by
     * their PUBLISHED shares), with the shared country/type/tags facets.
     */
    public function places(ProfilePlacesRequest $request, User $user): JsonResponse
    {
        // Privacy gate runs in ProfilePlacesRequest::authorize() (before param
        // validation) so an invalid facet can't become a 404-vs-422 oracle.
        return $this->placeListResponse(
            $request,
            fn (PlaceFilters $filters, PlaceOrder $order, int $take) => $this->places->listed(PlaceScope::publishedBy($user), $filters, $order, $take),
        );
    }

    /**
     * The user's PUBLIC lists (T-071) — visiting a profile surfaces their public
     * Lists (T-062/T-063) alongside their map + places. Private lists never leak.
     */
    public function lists(Request $request, User $user): JsonResponse
    {
        $this->assertViewable($request, $user);

        return ApiResponse::collection(PlaceListResource::collection($this->lists->publicOf($user)));
    }

    /**
     * The accounts that follow this user (T-039). Same private-profile 404 gate;
     * a follower who has since gone private is withheld (null) like everywhere
     * else, but their edge still paginates.
     */
    public function followers(Request $request, User $user): JsonResponse
    {
        $this->assertViewable($request, $user);

        $page = $this->followPage($request, fn (int $take, ?int $beforeId) => $this->follows->followersOf($user, $take, $beforeId));

        return ApiResponse::page($page->items->map(fn (Follow $f): array => [
            'id' => (string) $f->id,
            'user' => ($f->follower && $f->follower->is_public) ? new UserSummaryResource($f->follower) : null,
        ]), $page);
    }

    /**
     * The users + influencers this user follows (T-039). Same shape as
     * GET /me/follows, but for an arbitrary (viewable) profile.
     */
    public function following(Request $request, User $user): JsonResponse
    {
        $this->assertViewable($request, $user);

        $page = $this->followPage($request, fn (int $take, ?int $beforeId) => $this->follows->followedBy($user, $take, $beforeId));

        return ApiResponse::page(FollowResource::collection($page->items), $page);
    }

    /**
     * Both lists keyset on Follow.id desc, so one cursor namespace serves both.
     *
     * @param  callable(int, int|null): Collection<int, Follow>  $rows
     * @return KeysetPage<Follow>
     */
    private function followPage(Request $request, callable $rows): KeysetPage
    {
        $validated = $request->validate([
            'limit' => ['nullable', 'integer', 'between:1,100'],
            'cursor' => ['nullable', 'string', 'max:1024'],
        ]);

        return KeysetPage::newestIds(
            $validated['cursor'] ?? null,
            (int) ($validated['limit'] ?? 25),
            'profile-follows',
            $rows,
        );
    }

    /** Private profiles 404 for everyone but their owner (no existence leak). */
    /**
     * One gate for every profile read path — see {@see ProfileVisibility} for
     * why the rule does not live here any more.
     */
    private function assertViewable(Request $request, User $user): void
    {
        ProfileVisibility::assert($request->user('sanctum'), $user);
    }
}
