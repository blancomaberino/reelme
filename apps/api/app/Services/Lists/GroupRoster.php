<?php

namespace App\Services\Lists;

use App\Models\PlaceListItem;
use App\Models\User;

/**
 * The people of one group as ONE viewer may see them, owner first.
 *
 * Someone in a block with the viewer, or whose account is being deleted, is left
 * out of the list, of every count, and of the places they added. Reporting "5
 * people" above four names would say there is a block.
 */
final class GroupRoster
{
    /**
     * @param  array<int, User>  $people  keyed by user id, owner first
     * @param  list<int>  $silenced  whose notes this viewer must not read
     */
    private function __construct(
        private readonly int $ownerId,
        private readonly array $people,
        private readonly array $silenced,
    ) {}

    /**
     * @param  iterable<User>  $people  everyone in the group, owner first
     * @param  list<int>  $invisible  who this viewer must not see
     * @param  list<int>  $departed  who has no account now: their words are not shown,
     *                               while those of somebody who merely left are
     */
    public static function seenBy(iterable $people, int $ownerId, array $invisible, array $departed): self
    {
        $seen = [];
        foreach ($people as $person) {
            if (! in_array($person->id, $invisible, true)) {
                $seen[$person->id] = $person;
            }
        }

        return new self($ownerId, $seen, [...$invisible, ...$departed]);
    }

    /** @return list<array<string, mixed>> */
    public function members(): array
    {
        return array_values(array_map($this->describe(...), $this->people));
    }

    /**
     * Who added this place: only somebody still in the group. A person who left
     * is not introduced to whoever joins later.
     *
     * @return array<string, mixed>|null
     */
    public function addedBy(PlaceListItem $item): ?array
    {
        $person = $this->people[$item->added_by_user_id ?? 0] ?? null;

        return $person === null ? null : $this->describe($person);
    }

    /** A note is its author's words, so it is hidden along with their name. */
    public function note(PlaceListItem $item): ?string
    {
        return in_array($item->added_by_user_id, $this->silenced, true) ? null : $item->note;
    }

    /**
     * Shape of `group-member.json`. Not UserSummaryResource: that one is for
     * people who agreed to PUBLIC attribution, and a private profile is shown
     * here because its owner chose to join (the join screen says so).
     *
     * @return array<string, mixed>
     */
    private function describe(User $person): array
    {
        return [
            'id' => (string) $person->id,
            'username' => $person->username,
            'name' => $person->name,
            'role' => $person->id === $this->ownerId ? 'owner' : 'member',
        ];
    }
}
