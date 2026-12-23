<?php

namespace App\Support\Places;

use App\Models\Influencer;
use App\Models\PlaceList;
use App\Models\User;

/**
 * Whose places are asked for. Always within what everybody may see: a hidden place
 * is in nobody's scope.
 *
 * It takes models and not ids because it grants what it names. Check first that the
 * caller may see that person or open that list, and never build one from a request.
 */
final readonly class PlaceScope
{
    private function __construct(
        public ?User $mine = null,
        public ?User $publishedBy = null,
        public ?User $followedBy = null,
        public ?Influencer $promotedBy = null,
        public ?PlaceList $list = null,
    ) {}

    public static function everybody(): self
    {
        return new self;
    }

    /** What they shared or saved, less what they hid. */
    public static function mine(User $user): self
    {
        return new self(mine: $user);
    }

    public static function publishedBy(User $user): self
    {
        return new self(publishedBy: $user);
    }

    /** From the people and influencers they follow. */
    public static function followedBy(User $user): self
    {
        return new self(followedBy: $user);
    }

    public static function promotedBy(Influencer $influencer): self
    {
        return new self(promotedBy: $influencer);
    }

    /** Its own rows keep the answer small, so a map of it may be any width. */
    public function boundsItself(): bool
    {
        return $this->list !== null;
    }

    /** Only those of them in this list, which the caller has been let open. */
    public function inList(PlaceList $list): self
    {
        return new self($this->mine, $this->publishedBy, $this->followedBy, $this->promotedBy, $list);
    }
}
