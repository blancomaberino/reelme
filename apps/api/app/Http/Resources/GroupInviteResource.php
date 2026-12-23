<?php

namespace App\Http\Resources;

use App\Models\PlaceList;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * What an invite shows before joining (`group-invite.json`): enough to know whose
 * group this is, and none of its places or its other members. Expects a list from
 * `PlaceListRepository::countedWithOwner`.
 *
 * @mixin PlaceList
 */
class GroupInviteResource extends JsonResource
{
    /** @param  bool  $joined  whether the person asking is in the group already */
    public function __construct(PlaceList $group, private readonly bool $joined)
    {
        parent::__construct($group);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'name' => $this->name,
            'owner_username' => $this->user->username,
            'members_count' => $this->visiblePeopleCount(),
            'items_count' => (int) $this->items_count,
            // Where to go instead of joining again.
            'list_id' => $this->joined ? (string) $this->id : null,
        ];
    }
}
