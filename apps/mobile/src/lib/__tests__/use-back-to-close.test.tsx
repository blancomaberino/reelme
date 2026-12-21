import { act, renderHook } from '@testing-library/react-native';
import { BackHandler } from 'react-native';

import { useBackToClose } from '../use-back-to-close';

// The default mock always runs the effect; here focus has to be switchable,
// because "not while another screen is on top" is half of what the hook claims.
let mockFocused = true;
jest.mock('expo-router', () => {
  const { useEffect } = jest.requireActual<typeof import('react')>('react');
  return {
    useFocusEffect: (effect: () => void | (() => void)) => {
      const focused = mockFocused;
      useEffect(() => (focused ? effect() : undefined), [effect, focused]);
    },
  };
});
beforeEach(() => {
  mockFocused = true;
});

let handlers: (() => boolean | null | undefined)[] = [];
beforeEach(() => {
  handlers = [];
  jest.spyOn(BackHandler, 'addEventListener').mockImplementation((_name, handler) => {
    handlers.push(handler as () => boolean | null | undefined);
    return { remove: () => void (handlers = handlers.filter((h) => h !== handler)) };
  });
});
afterEach(() => jest.restoreAllMocks());

/** Press back the way the OS does: last subscriber first, until one claims it. */
const pressBack = () => {
  let claimed = false;
  act(() => {
    claimed = [...handlers].reverse().some((h) => h() === true);
  });
  return claimed;
};

it('closes the overlay and claims the press', () => {
  const onClose = jest.fn();
  renderHook(() => useBackToClose(true, onClose));

  expect(pressBack()).toBe(true);
  expect(onClose).toHaveBeenCalledTimes(1);
});

it('lets the press through once the overlay is closed', () => {
  const onClose = jest.fn();
  const { rerender } = renderHook(({ open }: { open: boolean }) => useBackToClose(open, onClose), {
    initialProps: { open: true },
  });
  rerender({ open: false });

  expect(pressBack()).toBe(false);
  expect(onClose).not.toHaveBeenCalled();
});

it('does not take the press from a screen on top of it', () => {
  const onClose = jest.fn();
  const { rerender } = renderHook(() => useBackToClose(true, onClose));
  mockFocused = false;
  rerender({});

  expect(pressBack()).toBe(false);
  expect(onClose).not.toHaveBeenCalled();
});
