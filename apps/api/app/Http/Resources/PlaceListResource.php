<?php

namespace App\Http\Resources;

use App\Models\PlaceList;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A place list in index form (T-062): metadata + item count. The places
 * themselves are in {@see PlaceListDetailResource}. Expects a list from
 * `PlaceListRepository`'s `publicOf`, `openTo`, `countedFor` or `countedWithOwner`:
 * any other has no counts, and would say 0.
 *
 * @mixin PlaceList
 */
class PlaceListResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => (string) $this->id,
            'name' => $this->name,
            'slug' => $this->slug,
            'public_slug' => $this->public_slug,
            'is_public' => (bool) $this->is_public,
            'is_group' => (bool) $this->is_group,
            'role' => $this->roleOf($request->user('sanctum')),
            'members_count' => $this->when((bool) $this->is_group, fn () => $this->visiblePeopleCount()),
            'items_count' => (int) $this->items_count,
            // Present only when the index was queried with ?contains={placeId}.
            'contains' => $this->when(isset($this->contains), fn () => (bool) $this->contains),
            // Only attribute a public-profile owner (see PlaceListDetailResource).
            'owner' => $this->whenLoaded(
                'user',
                fn () => $this->user?->is_public ? new UserSummaryResource($this->user) : null,
            ),
            'created_at' => $this->created_at?->toIso8601ZuluString(),
            'updated_at' => $this->updated_at?->toIso8601ZuluString(),
        ];
    }
}
