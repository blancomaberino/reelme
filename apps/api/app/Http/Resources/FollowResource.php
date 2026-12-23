<?php

namespace App\Http\Resources;

use App\Models\Follow;
use App\Models\Influencer;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One account somebody follows: the edge, with its followee as a summary.
 *
 * A followee who went private since is withheld like everywhere else
 * ({@see UserSummaryResource}); the edge, and its unfollow id, stays visible. So
 * does an edge whose followee was deleted.
 *
 * @mixin Follow
 */
class FollowResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $followee = $this->followee;

        return [
            'id' => (string) $this->id,
            'followable_type' => $this->followee_type,
            'followee' => match (true) {
                $followee instanceof User && $followee->is_public => new UserSummaryResource($followee),
                $followee instanceof Influencer => new InfluencerSummaryResource($followee),
                default => null,
            },
        ];
    }
}
