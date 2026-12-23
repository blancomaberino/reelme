<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\ApiResponse;
use App\Http\Controllers\Controller;
use App\Http\Requests\GroupInviteRequest;
use App\Http\Resources\GroupInviteResource;
use App\Http\Resources\PlaceListResource;
use App\Models\PlaceList;
use App\Models\User;
use App\Repositories\Contracts\PlaceListRepository;
use App\Services\Lists\GroupMembership;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Inviting to, joining and leaving a group. The group's places are read and
 * written through {@see PlaceListController}, like any other list's.
 */
class GroupController extends Controller
{
    public function __construct(
        private readonly GroupMembership $membership,
        private readonly PlaceListRepository $lists,
    ) {}

    /** Owner only: the link's token, minted when there is no live one. */
    public function invite(Request $request, PlaceList $list): JsonResponse
    {
        $this->assertGroupOwner($request, $list);

        return ApiResponse::item(['token' => $this->membership->invite($list, $this->me($request))]);
    }

    /** Owner only: the link stops working. */
    public function revokeInvite(Request $request, PlaceList $list): JsonResponse
    {
        $this->assertGroupOwner($request, $list);
        $this->membership->revokeInvite($list, $this->me($request));

        return ApiResponse::noContent();
    }

    public function preview(GroupInviteRequest $request): JsonResponse
    {
        $me = $this->me($request);
        $group = $this->lists->countedWithOwner($this->membership->resolve($request->validated('token'), $me), $me);

        // Asked of the group as it is shown: it may have changed hands since the invite was found.
        return ApiResponse::item(new GroupInviteResource($group, joined: $this->lists->isOpenTo($group, $me)));
    }

    public function accept(GroupInviteRequest $request): JsonResponse
    {
        $me = $this->me($request);
        $group = $this->membership->accept($request->validated('token'), $me);

        return ApiResponse::item(new PlaceListResource($this->lists->countedWithOwner($group, $me)));
    }

    /**
     * A member leaves, or the owner puts one out. Anyone else, and a user who is
     * not in the group, gets the 404 a missing group gives.
     */
    public function removeMember(Request $request, PlaceList $list, int $userId): JsonResponse
    {
        $me = $this->me($request);
        abort_unless($list->is_group && $this->lists->isOpenTo($list, $me), 404);

        if ($userId === $me->id) {
            $this->membership->leave($list, $me);
        } else {
            abort_unless($this->membership->evict($list, $me, $userId), 404);
        }

        return ApiResponse::noContent();
    }

    private function assertGroupOwner(Request $request, PlaceList $list): void
    {
        abort_unless($list->is_group && $list->isOwnedBy($this->me($request)), 404);
    }

    private function me(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }
}
