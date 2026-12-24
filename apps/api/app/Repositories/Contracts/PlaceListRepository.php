<?php

namespace App\Repositories\Contracts;

use App\Models\Builders\PlaceListQueryBuilder;
use App\Models\Place;
use App\Models\PlaceList;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * Lists and the places in them, groups included. A group's people, link and owner
 * are in {@see GroupRepository}. Whoever changes a group holds its lock first.
 */
interface PlaceListRepository
{
    /**
     * A user's public lists, last updated first, with item counts and owner.
     * At most 100: the rest are not reachable from a profile.
     *
     * @return Collection<int, PlaceList>
     */
    public function publicOf(User $owner): Collection;

    /**
     * Every list this user can open, last updated first, with the counts THEY would
     * see. With `$holding`, each also says in `contains` whether it has that place.
     *
     * @return Collection<int, PlaceList>
     */
    public function openTo(User $viewer, ?int $holding = null): Collection;

    /**
     * Their own list, or a group they are in. Asked again every time, never cached.
     * The same rule as {@see PlaceListQueryBuilder::accessibleBy()}: change both.
     */
    public function isOpenTo(PlaceList $list, User $user): bool;

    /** The same by id: null when it does not exist or is not theirs to open. */
    public function findOpenTo(int $listId, User $user): ?PlaceList;

    /** A list being shared with everybody, by its link. */
    public function findShared(string $publicSlug): ?PlaceList;

    /** The list read again, with the counts this viewer would see in the index. */
    public function countedFor(PlaceList $list, User $viewer): PlaceList;

    /** The same with its owner loaded, for an answer that says whose it is. */
    public function countedWithOwner(PlaceList $list, User $viewer): PlaceList;

    public function start(User $owner, string $name, bool $isPublic = false, bool $isGroup = false): PlaceList;

    /** @param  array{name?: string, is_public?: bool}  $changes */
    public function edit(PlaceList $list, array $changes): void;

    public function remove(PlaceList $list): void;

    /**
     * A private copy for this user, with the places anybody can see, in their order.
     */
    public function copyFor(User $owner, PlaceList $source): PlaceList;

    /**
     * Put a place at the end of the list. False when it was in already: its note and
     * its position stay. In a group it is remembered who added it.
     */
    public function addPlace(PlaceList $list, Place $place, User $by, ?string $note): bool;

    public function takeOutPlace(PlaceList $list, Place $place): void;

    /**
     * Load everything needed to show the list to the person it belongs to, places
     * hidden from everybody else included.
     */
    public function loadForOwner(PlaceList $list): PlaceList;

    /** The same for anybody else, a group's people included: only places anybody can see. */
    public function loadForSharing(PlaceList $list): PlaceList;
}
