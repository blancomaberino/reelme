<?php

namespace App\Http\Resources;

use App\Models\PlaceList;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * What an invite shows before joining (`group-invite.json`): enough to know whose
 * group this is, and none of its places or its other members. Expects a list from
 * `withIndexCounts`.
 *
 * @mixin PlaceList
 */
class GroupInviteResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $joined = $request->user() !== null && $this->isAccessibleBy($request->user());

        return [
            'name' => $this->name,
            'owner_username' => $this->user->username,
            'members_count' => $this->visiblePeopleCount(),
            'items_count' => (int) $this->items_count,
            // Where to go instead of joining again.
            'list_id' => $joined ? (string) $this->id : null,
        ];
    }
}
