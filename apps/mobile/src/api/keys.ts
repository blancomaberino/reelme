// Central query-key factory — never inline string keys (05-mobile-app §1.3).

/** "My places" list facet filters that participate in the cache key (T-071). */
export type MyPlacesFilters = {
  /** ISO 3166-1 alpha-2 country code, or null for all. */
  country?: string | null;
  /** cuisine_primary ("type"), or null for all. */
  type?: string | null;
  tags?: string[];
  /** Only places running an offer you could redeem right now (T-047). */
  hasOffers?: boolean;
  sort?: 'recent' | 'popular';
};

/** Map filters that participate in the cache key (T-032). */
export type MapFilters = {
  cuisine?: string | null;
  price_range?: number | null;
  /** Card/bank/wallet with a payment discount (T-079), or null for all. */
  card?: string | null;
  /** Any of these cards: the person's own, while "with my cards" is on. */
  cards?: string[];
  tags?: string[];
  /** Restrict the map to one place list (T-062): the viewer's own, or a group's. */
  list?: { id: string; name: string; isGroup?: boolean } | null;
  /** Scope the map to who you follow / your own shares (T-039). Authed only. */
  filter?: 'following' | 'mine' | null;
};

/**
 * The key prefixes whose payloads the SERVER localizes — everything that must be
 * re-asked for when the app's language changes.
 *
 * It lives here, beside the factory, because that is where someone adding a
 * localized endpoint is already looking. The alternative — a literal in the
 * settings store — was wrong within one review: it invalidated `['places']`
 * alone, and missed tag labels (`TagResource.label` resolves `name_i18n` per
 * request) served under `['tags','catalog']`, `['me','places','tags']` and
 * `['search',…]`, plus `country_name` under `['me']` and the profile keys. The
 * visible result was a Spanish tag filter beside English hours — surviving cold
 * starts, because `['me','places','tags']` is persisted for 24h.
 *
 * Note `['me','places',…]` is NOT under the `places` prefix: the key layout and
 * the concept have already diverged once, which is exactly why this is a list
 * rather than a prefix match someone has to keep true in their head.
 *
 * Add an entry here when you add an endpoint that varies by `Accept-Language`.
 */
export const LOCALIZED_KEY_PREFIXES: readonly (readonly string[])[] = [
  ['places'],   // place detail: opening_hours lines are generated per locale (T-168)
  ['me'],       // my-places tags + facets, and country_name on the viewer
  ['tags'],     // the tag catalog's labels
  ['search'],   // search results carry tag labels
  ['profile'],  // another user's country_name
  ['influencer'],
] as const;

export const queryKeys = {
  me: ['me'] as const,
  /** Daily allowance from GET /me meta (T-051). Separate key: it goes stale on
   *  a clock the profile does not follow, and must not force a profile refetch. */
  quotas: () => ['me', 'quotas'] as const,
  /** Accounts the viewer has blocked (T-054). */
  blocks: () => ['me', 'blocks'] as const,
  // `detail` is a NAMESPACE, not decoration, and it is what lets
  // `isPersistableKey` be an allowlist instead of a deny-list. Place details are
  // the only thing under `places` that may be written to disk; every other key
  // here is a public discovery slice that must not be. While details were
  // `['places', <slug>]`, "is this a detail?" could only be answered as "the
  // second segment is a string that is not one of the names we remembered to
  // exclude" — and T-158's Tonight key was the second discovery slice to be
  // forgotten in that list. Under this namespace the question is `key[1] ===
  // 'detail'`, which no new key can accidentally satisfy.
  //
  // Prefix relationships are unchanged: `place(slug)` still prefixes
  // `placeSources(slug)`, so the four call sites that invalidate a place by it
  // still take its sources with it, and `LOCALIZED_KEY_PREFIXES`' `['places']`
  // still covers both.
  place: (slug: string) => ['places', 'detail', slug] as const,
  placeSources: (slug: string) => ['places', 'detail', slug, 'sources'] as const,
  // Quantized bbox + banded zoom keep tiny pans on one cache entry (T-032).
  //
  // The viewer's position (T-156) is deliberately NOT part of this key, and that
  // is a correction rather than an omission. It was, briefly — the response does
  // depend on it, so it looked right — and it broke T-103's offline map: this
  // key is PERSISTED for the viewer's own scope, so a cold start asks with
  // `near: null` while last session's entry sits on disk under a coordinate, and
  // the fix that then arrives is quantized to ~11 m, which a new GPS reading
  // essentially never reproduces. Two misses, and the airplane-mode cold start
  // that persistence exists for renders an empty map.
  //
  // Freshness is handled where it belongs instead: `useMapPlaces` refetches when
  // the viewer point changes. Same result, and the cache entry stays addressable
  // by a device that does not know where it is yet.
  //
  // Keeping the position out of the KEY does not keep it off the disk, and this
  // is the spot where a reader would conclude otherwise. The persisted payload
  // carries each pin's `lat`/`lng` beside its `distance_m`, which locates the
  // viewer by trilateration even though no key segment mentions them. See the
  // "what this function can and cannot promise" note in `lib/query-persist.ts`.
  mapPlaces: (quantizedBbox: string, zoomBand: number, filters: MapFilters) =>
    ['places', 'map', quantizedBbox, zoomBand, filters] as const,
  feed: (scope: string) => ['feed', scope] as const,
  /** The personal "my places" list (T-071), keyed by its active facet filters. */
  myPlaces: (filters: MyPlacesFilters) => ['me', 'places', filters] as const,
  /** Prefix covering every my-places facet variant — for invalidation. */
  myPlacesAll: () => ['me', 'places'] as const,
  /** The discovery-tag facet of my places, for the filter autocomplete (ADR-084). */
  myPlacesTags: () => ['me', 'places', 'tags'] as const,
  /** Country + type facets of my places over the FULL collection (T-088). */
  myPlacesFacets: () => ['me', 'places', 'facets'] as const,
  /** Prefix covering every map viewport/filter entry — for invalidation. */
  mapAll: () => ['places', 'map'] as const,
  search: (q: string, types: string) => ['search', q, types] as const,
  /** Broad tag catalog searched client-side by the filter autocomplete. */
  tagsCatalog: () => ['tags', 'catalog'] as const,
  /** Localized ISO 3166-1 country catalog (T-110). Keyed by locale because the
   *  whole payload is the localization — sharing one entry across languages
   *  would leave the picker in the previous language after a toggle. */
  countries: (locale: string) => ['countries', locale] as const,
  /** Distinct payment-discount cards for the map filter (T-079). */
  paymentCards: () => ['places', 'payment-cards'] as const,
  placesByTag: (slug: string) => ['places', 'tag', slug] as const,
  /**
   * Tonight (T-158). Every input is IN the key — that is what makes changing
   * the zone, the dish or the open-now toggle re-ask rather than re-render the
   * page already in hand.
   *
   * `near` is `string | null` for the same reason {@link nearParam} returns
   * null: "no position" is one state, and it had grown two spellings. Typing it
   * `string` here forced every caller to `?? ''` on the way in, which is how the
   * empty-string sentinel kept coming back after the parameter itself stopped
   * using one.
   */
  tonight: (near: string | null, radiusM: number, dish: string, openNow: boolean, cards: string[]) =>
    ['places', 'tonight', near, radiusM, dish, openNow, cards] as const,
  share: (id: string) => ['shares', id] as const,
  /** The viewer's recent-shares list (ingest history), keyed by page size. */
  sharesList: (limit: number) => ['shares', 'list', limit] as const,
  /** Prefix covering every recent-shares page — for invalidation. */
  sharesListAll: () => ['shares', 'list'] as const,
  lists: () => ['lists'] as const,
  list: (id: string) => ['lists', id] as const,
  /** The lists flagged with whether they hold one place, and the prefix of all of those. */
  listsContaining: (placeId: string) => ['lists', 'contains', placeId] as const,
  listsContainingAll: () => ['lists', 'contains'] as const,
  /** An invite, by its token. NOT under `lists`, whose entries are written to
   *  disk: the token is a credential. */
  groupInvite: (token: string) => ['group-invite', token] as const,
  /** A public, shared list keyed by its global public_slug (T-063). */
  publicList: (slug: string) => ['lists', 'public', slug] as const,
  /** Another user's public profile + viewer follow state (T-039). */
  profile: (username: string) => ['profile', username] as const,
  /** An influencer's public profile + viewer follow state (T-039). */
  influencer: (id: string) => ['influencer', id] as const,
  /** The viewer's own claim on an influencer identity (T-038 flow, T-039 UI). */
  influencerClaim: (id: string) => ['influencer', id, 'claim'] as const,
  /** The notification center list (T-040) — one infinite query, badge included. */
  notifications: () => ['notifications'] as const,
  /** The operator's own offers across every venue they run (T-042). */
  myOffers: () => ['offers', 'mine'] as const,
  /** One offer, for the edit form. */
  offer: (id: string) => ['offers', id] as const,
  /** The venues the caller operates — a verified place claim each (T-041/T-042). */
  venues: () => ['me', 'venues'] as const,
  /** Corrections still awaiting moderation on those venues (T-083). Nested under
   *  `venues` so approving one and re-fetching the venue list stay one prefix. */
  venueSuggestions: () => ['me', 'venues', 'suggestions'] as const,
  /** One redemption, polled while it is live (T-047). */
  redemption: (id: string) => ['redemptions', id] as const,
  /** The diner's own codes. */
  myRedemptions: () => ['redemptions', 'mine'] as const,
  /** A venue's redemption log (T-047 verify invalidates it). */
  placeRedemptions: () => ['redemptions', 'place'] as const,
  /**
   * The device's own position (T-047). Cached as a query so the offers browse
   * does not re-prompt for a fix on every visit, and so the retry after a
   * refusal is a refetch rather than a second code path.
   */
  deviceLocation: () => ['device', 'location'] as const,
  /**
   * The viewer's position for DISTANCES (T-156). Separate from
   * `deviceLocation` on purpose: that one is fetched by `locateUser`, which
   * PROMPTS, and this one must never prompt. One key with two query functions
   * is a race over which of them a screen happens to mount first.
   */
  viewerPosition: () => ['device', 'viewer-position'] as const,
  /** Nearby active offers for the diner browse (T-047). `near` is nullable for
   *  the reason given on {@link tonight} above. */
  nearbyOffers: (near: string | null, radiusM: number) =>
    ['offers', 'nearby', near, radiusM] as const,
  /** Balance, Connect state and recent entries (T-046). Never cached — money. */
  wallet: () => ['wallet'] as const,
  walletLedger: () => ['wallet', 'ledger'] as const,
  walletPayouts: () => ['wallet', 'payouts'] as const,
  /**
   * The influencer earnings funnel (T-048), keyed by its window — the three
   * periods are three different answers, so they must not share a cache entry.
   */
  influencerDashboard: (period: string) => ['wallet', 'dashboard', period] as const,
  /** The caller's 2FA state (T-068). Not nested under `me` — invalidating the
   *  profile must not re-fetch it, and vice versa. */
  twoFactor: () => ['two-factor'] as const,
  followers: (username: string) => ['profile', username, 'followers'] as const,
  following: (username: string) => ['profile', username, 'following'] as const,
  /** A user's public places list + public Lists shown on their profile (T-071). */
  userPlaces: (username: string) => ['profile', username, 'places'] as const,
  userLists: (username: string) => ['profile', username, 'lists'] as const,
};
