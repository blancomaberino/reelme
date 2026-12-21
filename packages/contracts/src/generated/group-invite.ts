/**
 * GENERATED — do not edit; run `npm run generate` in packages/contracts.
 * Source of truth: packages/contracts/schemas/group-invite.json
 */
/**
 * What an invite link shows before joining — POST /api/v1/group-invites/preview. None of the group's places, and nobody in it but the owner.
 */
export interface GroupInvite {
  name: string;
  owner_username: string;
  members_count: number;
  items_count: number;
  /**
   * Set only when the viewer is already in the group.
   */
  list_id: string | null;
}
