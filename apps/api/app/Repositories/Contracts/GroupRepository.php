<?php

namespace App\Repositories\Contracts;

use App\Models\PlaceList;
use App\Models\PlaceListMember;
use App\Models\User;
use App\Services\Lists\GroupMembership;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * A group's people, its link and its owner. Only {@see GroupMembership} uses it: the
 * rules and the order of the locks are there, the rows are here.
 */
interface GroupRepository
{
    /** Wait until no other account is leaving, and keep others waiting until this transaction ends. */
    public function lockDepartures(): void;

    /** The group as it is now, its row locked. Null when it is gone. */
    public function lock(PlaceList $group): ?PlaceList;

    /**
     * Every group any of these people owns or is in, locked in id order.
     *
     * @param  list<int>  $userIds
     * @return Collection<int, PlaceList>
     */
    public function lockThoseOf(array $userIds): Collection;

    /**
     * Every group this user owns, read and locked at once, in id order.
     *
     * @return Collection<int, PlaceList>
     */
    public function lockOwnedBy(User $owner): Collection;

    /** Whether or not the link is still good. */
    public function findByInvite(string $token): ?PlaceList;

    /** False while the owner is banned or on their way out. */
    public function hasActiveOwner(PlaceList $group): bool;

    /** Members whose account is active. The owner is not one of them. */
    public function countActiveMembers(PlaceList $group): int;

    public function join(PlaceList $group, User $user): void;

    /**
     * How many of them were in.
     *
     * @param  list<int>  $userIds
     */
    public function takeOut(PlaceList $group, array $userIds): int;

    /** Take somebody out of every group they joined; says how many. */
    public function takeOutOfAll(User $user): int;

    /**
     * Which of these people are members of which of these groups.
     *
     * @param  list<int>  $groupIds
     * @param  list<int>  $userIds
     * @return array<int, list<int>> user ids by group id, only groups with somebody
     */
    public function membersAmong(array $groupIds, array $userIds): array;

    public function openInvite(PlaceList $group, string $token, CarbonInterface $until): void;

    public function dropInvite(PlaceList $group): void;

    /** Who joined first, of those whose account is active. */
    public function oldestActiveMember(PlaceList $group): ?PlaceListMember;

    /** Who joined first, of those on their way out who can still change their mind. */
    public function oldestReturningMember(PlaceList $group): ?PlaceListMember;

    /** Who joined first, of those an admin banned. */
    public function oldestBannedMember(PlaceList $group): ?PlaceListMember;

    /** The heir becomes the owner, the owner a member, and the link stops working. */
    public function passTo(PlaceList $group, PlaceListMember $heir): void;

    /**
     * The people of the group, owner first and then as they joined. Banned accounts
     * and those on their way out are left out.
     *
     * @return Collection<int, User>
     */
    public function people(PlaceList $group): Collection;

    /**
     * Who added a place here and has no account any more, or not for now. Somebody
     * who only left the group is not one of them.
     *
     * @return list<int>
     */
    public function departedContributors(PlaceList $group): array;
}
