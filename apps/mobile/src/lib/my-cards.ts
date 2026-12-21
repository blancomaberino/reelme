/** Two labels for one card: the API filters by card without minding case, so this does too. */
export function sameCard(a: string, b: string): boolean {
  return a.trim().toLowerCase() === b.trim().toLowerCase();
}

export function hasCard(cards: string[], card: string): boolean {
  return cards.some((other) => sameCard(other, card));
}

/** The person's cards first, each half in the order it came. */
export function splitByMyCards<T extends { card: string }>(items: T[], myCards: string[]): { mine: T[]; others: T[] } {
  const isMine = (item: T) => hasCard(myCards, item.card);
  return { mine: items.filter(isMine), others: items.filter((item) => !isMine(item)) };
}

/** What the account was last known to have, and whose account it is. */
export type AccountCards = { id: string; cards: string[] };

/** What the phone remembers. `account` is null for a guest. */
export type SavedCards = { cards: string[]; account: AccountCards | null };

const strings = (value: unknown): string[] | null =>
  Array.isArray(value) ? value.filter((card): card is string => typeof card === 'string') : null;

/**
 * What was saved on the device. Something unreadable is a phone that knows nothing,
 * never an account with no cards: that would take them all off the account.
 */
export function readCards(saved: string | null): SavedCards {
  const nothing: SavedCards = { cards: [], account: null };
  if (!saved) return nothing;
  try {
    const parsed = JSON.parse(saved) as { cards?: unknown; account?: { id?: unknown; cards?: unknown } | null } | null;
    const cards = strings(parsed?.cards);
    if (!cards) return nothing;
    const id = parsed?.account?.id;
    const known = strings(parsed?.account?.cards);
    return { cards, account: typeof id === 'string' && known ? { id, cards: known } : null };
  } catch {
    return nothing;
  }
}

export type CardChanges = { add: string[]; remove: string[] };

export function cardChanges(from: string[], to: string[]): CardChanges {
  return { add: to.filter((card) => !hasCard(from, card)), remove: from.filter((card) => !hasCard(to, card)) };
}

export function applyCardChanges(cards: string[], { add, remove }: CardChanges): string[] {
  const kept = cards.filter((card) => !hasCard(remove, card));
  return [...kept, ...add.filter((card) => !hasCard(kept, card))];
}

export function noChanges({ add, remove }: CardChanges): boolean {
  return add.length === 0 && remove.length === 0;
}
