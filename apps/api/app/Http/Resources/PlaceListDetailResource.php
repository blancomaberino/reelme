<?php

namespace App\Http\Resources;

use App\Models\PlaceList;
use App\Models\PlaceListItem;
use App\Services\Lists\GroupRoster;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A place list with its places (T-062). Each item carries the owner's note +
 * position plus a map-ready place summary, so a client can render the list and
 * drop pins without a second query. Expects a list from
 * `PlaceListRepository::loadForOwner`, for its owner only, or `loadForSharing`, for
 * anybody else, a group's people included.
 *
 * A group's roster is passed in, never looked up: without one there are no
 * `members` and no `added_by`, which is what the public read must send.
 *
 * @mixin PlaceList
 */
class PlaceListDetailResource extends JsonResource
{
    public function __construct(PlaceList $list, private readonly ?GroupRoster $roster = null)
    {
        parent::__construct($list);
    }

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
            // Attribute only owners who consented to public attribution — a
            // private-profile user who shares a list must not leak their
            // identity (matches FeedItemResource/PlaceSourceResource).
            'owner' => $this->whenLoaded(
                'user',
                fn () => $this->user?->is_public ? new UserSummaryResource($this->user) : null,
            ),
            'is_group' => (bool) $this->is_group,
            'role' => $this->roleOf($request->user('sanctum')),
            'members' => $this->when($this->roster !== null, fn () => $this->roster?->members()),
            'items_count' => $this->items->count(),
            'items' => $this->items->map(fn (PlaceListItem $item) => [
                'note' => $this->roster === null ? $item->note : $this->roster->note($item),
                ...($this->roster === null ? [] : ['added_by' => $this->roster->addedBy($item)]),
                'position' => (int) $item->position,
                'place' => new PlaceSummaryResource($item->place),
            ])->values(),
            'created_at' => $this->created_at?->toIso8601ZuluString(),
            'updated_at' => $this->updated_at?->toIso8601ZuluString(),
        ];
    }
}
