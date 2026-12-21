/** Two labels for one card: the API filters by card without minding case, so this does too. */
export function sameCard(a: string, b: string): boolean {
  return a.trim().toLowerCase() === b.trim().toLowerCase();
}

/** The person's cards first, each half in the order it came. */
export function splitByMyCards<T extends { card: string }>(items: T[], myCards: string[]): { mine: T[]; others: T[] } {
  const isMine = (item: T) => myCards.some((card) => sameCard(card, item.card));
  return { mine: items.filter(isMine), others: items.filter((item) => !isMine(item)) };
}

/** What was saved on the device, or no cards when it cannot be read. */
export function readCards(saved: string): string[] {
  try {
    const parsed: unknown = JSON.parse(saved);
    return Array.isArray(parsed) ? parsed.filter((card): card is string => typeof card === 'string') : [];
  } catch {
    return [];
  }
}
