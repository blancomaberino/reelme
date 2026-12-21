/**
 * GENERATED — do not edit; run `npm run generate` in packages/contracts.
 * Source of truth: packages/contracts/schemas/group-member.json
 */
/**
 * A person in a group, as the other people in it see them. Not a UserSummary: that one is only for people who agreed to PUBLIC attribution, while a private profile does appear here, because they chose to join.
 */
export interface GroupMember {
  id: string;
  username: string;
  name: string | null;
  avatar_path: string | null;
  role: 'owner' | 'member';
}
