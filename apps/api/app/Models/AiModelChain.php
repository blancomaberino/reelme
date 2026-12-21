<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One change of the model order made on /admin/ai-models. Never updated: the
 * newest row of a driver is the one in force, the rest are the history.
 *
 * @property int $id
 * @property string $driver
 * @property list<string>|null $steps null = the order of the server configuration
 * @property int|null $set_by_user_id
 * @property Carbon $created_at
 * @property-read User|null $setBy
 */
class AiModelChain extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['driver', 'steps', 'set_by_user_id'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['steps' => 'array'];
    }

    /** @return BelongsTo<User, $this> */
    public function setBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'set_by_user_id');
    }
}
