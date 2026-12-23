<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\ApiResponse;
use App\Http\Controllers\Controller;
use App\Http\Resources\FollowResource;
use App\Models\Follow;
use App\Models\Influencer;
use App\Models\User;
use App\Notifications\NewFollower;
use App\Repositories\Contracts\FollowRepository;
use App\Support\KeysetCursor;
use App\Support\KeysetPage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Follows (T-037, 03 §2.10): a user follows users or influencers. The edge
 * and its counters move together, in {@see FollowRepository}.
 */
class FollowController extends Controller
{
    public function __construct(private readonly FollowRepository $follows) {}

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'followable_type' => ['required', Rule::in(['user', 'influencer'])],
            'followable_id' => ['required', 'integer', 'min:1'],
        ]);

        $me = $request->user();
        $type = (string) $validated['followable_type'];
        $id = (int) $validated['followable_id'];

        $followee = $this->resolveFollowee($request, $type, $id);

        // No self-follow — directly or via your own claimed influencer identity.
        $selfTarget = ($type === 'user' && $followee->id === $me->id)
            || ($followee instanceof Influencer && $followee->claimed_by_user_id === $me->id);
        abort_if($selfTarget, 422, 'You cannot follow yourself.');

        $existing = $this->follows->edgeBetween($me, $followee);
        if ($existing !== null) {
            return ApiResponse::item(['id' => (string) $existing->id], [], 409);
        }

        $follow = $this->follows->follow($me, $followee);

        if ($follow->wasRecentlyCreated) {
            // Followed users hear about it; claimed influencers notify their
            // owner; unclaimed influencers have no inbox — silently fine.
            $notifiable = $followee instanceof User ? $followee : $followee->claimedBy;
            $notifiable?->notify(new NewFollower($me));
        }

        return ApiResponse::item(['id' => (string) $follow->id], [], $follow->wasRecentlyCreated ? 201 : 409);
    }

    public function destroy(Request $request, Follow $follow): JsonResponse
    {
        abort_unless($follow->follower_user_id === $request->user()->id, 403);

        $this->follows->unfollow($follow);

        return ApiResponse::noContent();
    }

    /** Who I follow — cursor-paginated, followees serialized as summaries. */
    public function follows(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'limit' => ['nullable', 'integer', 'between:1,100'],
            'cursor' => ['nullable', 'string', 'max:1024'],
        ]);
        $limit = (int) ($validated['limit'] ?? 25);
        $cursor = KeysetCursor::decode($validated['cursor'] ?? null, 'me-follows', 1);

        $beforeId = $cursor === null ? null : KeysetCursor::intKey($cursor[0]);

        $page = KeysetPage::fetch(
            $limit,
            'me-follows',
            fn (Follow $last) => [$last->id],
            fn (int $take) => $this->follows->followedBy($request->user(), $take, $beforeId),
        );

        return ApiResponse::page(FollowResource::collection($page->items), $page);
    }

    /**
     * The target must exist AND — for users — pass the same public-visibility
     * rule as their profile (a private account is unfollowable and looks
     * nonexistent).
     */
    private function resolveFollowee(Request $request, string $type, int $id): User|Influencer
    {
        $followee = $this->follows->findFollowable($type, $id);
        abort_if($followee === null, 404);
        abort_if($followee instanceof User && ! $followee->is_public && $followee->id !== $request->user()->id, 404);

        return $followee;
    }
}
