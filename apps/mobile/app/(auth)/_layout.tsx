import { Stack, useIsFocused, useNavigation } from 'expo-router';
import { CommonActions, type NavigationState } from 'expo-router/react-navigation';
import { useEffect } from 'react';

import { useSessionStore } from '@/stores/session';

/**
 * Welcome and the sign-in screens. A link opened over them (a group invite, a
 * place) leaves them underneath, and signing in from there would make Back lead
 * to "Create account" with a session already open. So wherever the session came
 * from, a covered copy takes itself out of the stack. Never the copy on screen:
 * that one is still finishing the sign-in, and leaves by its own `dismissTo`.
 */
export default function AuthLayout() {
  const navigation = useNavigation();
  const focused = useIsFocused();
  const authed = useSessionStore((s) => s.status === 'authed');

  useEffect(() => {
    if (!authed || focused) return;
    navigation.dispatch((state: NavigationState) => {
      const top = state.routes[state.index].key;
      const routes = state.routes.filter((r) => r.name !== '(auth)' || r.key === top);
      return CommonActions.reset({ ...state, routes, index: routes.findIndex((r) => r.key === top) });
    });
  }, [authed, focused, navigation]);

  return <Stack screenOptions={{ headerShown: false }} />;
}
