<?php

namespace App\Models;

use App\Models\Builders\PlaceQueryBuilder;
use App\Services\Moderation\BlockUsers;
use Database\Factories\PlaceListFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * A user's named collection of places (T-062). Owner-scoped curation; when
 * `is_public` it is readable by slug for sharing (T-063). The slug is derived
 * from the name and made unique within the owner on save.
 *
 * @property int $id
 * @property int $user_id
 * @property string $name
 * @property string|null $slug
 * @property string|null $public_slug globally-unique share token, minted on first publish (T-063)
 * @property bool $is_public
 * @property bool $is_group shared by several people ({@see PlaceListMember}); fixed at creation, never public
 * @property string|null $invite_token
 * @property Carbon|null $invite_expires_at
 * @property-read int|null $items_count withCount('items'), or {@see scopeWithIndexCounts}
 * @property-read int|null $others_count {@see scopeWithIndexCounts}
 * @property-read bool|null $owner_visible {@see scopeWithIndexCounts}
 * @property-read bool|null $contains withExists, only on the ?contains index query
 */
class PlaceList extends Model
{
    /** @use HasFactory<PlaceListFactory> */
    use HasFactory;

    protected $fillable = ['name', 'is_public'];

    protected function casts(): array
    {
        return ['is_public' => 'boolean', 'is_group' => 'boolean', 'invite_expires_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::saving(function (PlaceList $list): void {
            // (Re)derive the slug when the name changes or none is set yet,
            // keeping it unique within the owner (never across users).
            if ($list->isDirty('name') || blank($list->slug)) {
                $list->slug = $list->uniqueSlug((string) $list->name);
            }
            // Mint a stable, globally-unique public slug the first time a list
            // goes public; never regenerate it (a rename or re-share must not
            // change an already-shared link) (T-063).
            if ($list->is_public && blank($list->public_slug)) {
                $list->public_slug = $list->uniquePublicSlug((string) $list->name);
            }
        });
    }

    /** A globally-unique, readable-but-unguessable share token: name-slug + a
     *  6-char random suffix (retried on the astronomically-rare collision). */
    private function uniquePublicSlug(string $name): string
    {
        $base = Str::slug($name) ?: 'list';
        do {
            $slug = $base.'-'.Str::lower(Str::random(6));
        } while (static::query()->where('public_slug', $slug)->exists());

        return $slug;
    }

    private function uniqueSlug(string $name): string
    {
        $base = Str::slug($name) ?: 'list';
        $slug = $base;
        $n = 1;
        while (
            static::query()
                ->where('user_id', $this->user_id)
                ->where('slug', $slug)
                ->when($this->exists, fn ($q) => $q->whereKeyNot($this->getKey()))
                ->exists()
        ) {
            $slug = $base.'-'.(++$n);
        }

        return $slug;
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Lists this user can open: their own, plus the groups they joined.
     *
     * @param  Builder<PlaceList>  $query
     */
    public function scopeAccessibleBy(Builder $query, User $user): void
    {
        // One id set rather than an OR over a correlated EXISTS, which no index can
        // serve: each half here has its own.
        $query->whereIn('place_lists.id', self::query()->select('id')->where('user_id', $user->id)
            ->union(PlaceListMember::query()->select('place_list_id')->where('user_id', $user->id)
                ->whereHas('list', fn ($q) => $q->where('is_group', true))));
    }

    /**
     * The numbers an index row shows. For a group both are what THIS viewer would
     * count on opening it: only places they can see, only people they can see.
     *
     * @param  Builder<PlaceList>  $query
     */
    public function scopeWithIndexCounts(Builder $query, User $viewer): void
    {
        $invisible = app(BlockUsers::class)->invisibleTo($viewer->id);

        $query
            ->withCount([
                'items' => fn ($q) => $q->where(fn ($w) => $w
                    ->whereRaw('not place_lists.is_group')
                    ->orWhereHas('place', function ($p): void {
                        /** @var PlaceQueryBuilder $p */
                        $p->publiclyVisible();
                    })),
                'members as others_count' => fn ($q) => $q->whereNotIn('user_id', $invisible)->whereHas('user'),
            ])
            ->withExists(['user as owner_visible' => fn ($q) => $q->whereNotIn('users.id', $invisible)]);
    }

    /** This list read again, with the counts an index row carries. */
    public function countedFor(User $viewer): self
    {
        return self::query()->withIndexCounts($viewer)->findOrFail($this->id);
    }

    /** Everyone in the group the viewer can see, themselves and the owner included. */
    public function visiblePeopleCount(): int
    {
        return (int) $this->others_count + ($this->owner_visible ? 1 : 0);
    }

    public function isOwnedBy(User $user): bool
    {
        return (int) $this->user_id === (int) $user->id;
    }

    public function isAccessibleBy(User $user): bool
    {
        return $this->isOwnedBy($user)
            || ($this->is_group && $this->members()->where('user_id', $user->id)->exists());
    }

    /** What the viewer is to this list; null for a stranger on the public read. */
    public function roleOf(?User $viewer): ?string
    {
        return match (true) {
            $viewer === null => null,
            $this->isOwnedBy($viewer) => 'owner',
            $this->is_group => 'member',
            default => null,
        };
    }

    public function hasLiveInvite(): bool
    {
        return $this->invite_token !== null && $this->invite_expires_at?->isFuture() === true;
    }

    /** @return HasMany<PlaceListMember, $this> */
    public function members(): HasMany
    {
        return $this->hasMany(PlaceListMember::class);
    }

    /** @return HasMany<PlaceListItem, $this> */
    public function items(): HasMany
    {
        return $this->hasMany(PlaceListItem::class);
    }
}
