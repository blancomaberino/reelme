import { focusManager, onlineManager } from '@tanstack/react-query';
import { useEffect } from 'react';

import { useSessionStore } from '@/stores/session';
import { useSettingsStore } from '@/stores/settings';

import { syncMyCards } from '../my-cards';

/**
 * Keeps the cards of whoever is signed in the same here and in their account: on
 * launch and sign-in, after a change, and on coming back to the app or online.
 */
export function useMyCardsSync(): void {
  const userId = useSessionStore((s) => (s.status === 'authed' ? (s.user?.id ?? null) : null));
  const loaded = useSettingsStore((s) => s.cardsLoaded);
  const active = userId !== null && loaded;

  useEffect(() => {
    if (!active) return;
    void syncMyCards();
    const stops = [
      focusManager.subscribe((focused) => {
        if (focused) void syncMyCards();
      }),
      onlineManager.subscribe((online) => {
        if (online) void syncMyCards();
      }),
      useSettingsStore.subscribe((now, before) => {
        if (now.myCards !== before.myCards) void syncMyCards();
      }),
    ];
    return () => stops.forEach((stop) => stop());
  }, [active, userId]);
}
