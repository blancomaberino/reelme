<?php

namespace App\Models;

use App\Services\Lists\GroupMembership;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Someone who joined a group. The owner is `place_lists.user_id` and has no row
 * here. Written only by {@see GroupMembership}.
 *
 * @property int $id
 * @property int $place_list_id
 * @property int $user_id
 */
class PlaceListMember extends Model
{
    protected $fillable = ['place_list_id', 'user_id'];

    /** @return BelongsTo<PlaceList, $this> */
    public function list(): BelongsTo
    {
        return $this->belongsTo(PlaceList::class, 'place_list_id');
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
