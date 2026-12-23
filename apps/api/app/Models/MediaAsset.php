<?php

namespace App\Models;

use App\Enums\MediaKind;
use Database\Factories\MediaAssetFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $source_post_id
 * @property MediaKind $kind
 * @property string $storage_path
 * @property string $disk
 */
class MediaAsset extends Model
{
    /** @use HasFactory<MediaAssetFactory> */
    use HasFactory;

    // Written by the media pipeline (T-017), not user request input.
    protected $fillable = [
        'source_post_id', 'kind', 'storage_path', 'disk', 'mime', 'bytes',
        'duration_ms', 'width', 'height', 'sha256', 'frame_at_ms',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'kind' => MediaKind::class,
            'bytes' => 'integer',
            'duration_ms' => 'integer',
            'width' => 'integer',
            'height' => 'integer',
            'frame_at_ms' => 'integer',
        ];
    }

    /**
     * The pictures that can stand for a post, oldest first so it is always the same
     * one. A post also has dozens of keyframes no card shows.
     *
     * @param  Builder<MediaAsset>  $query
     */
    public function scopeThumbnails(Builder $query): void
    {
        $query->where('kind', MediaKind::Thumbnail)->orderBy('id');
    }

    /** @return BelongsTo<SourcePost, $this> */
    public function sourcePost(): BelongsTo
    {
        return $this->belongsTo(SourcePost::class);
    }
}
