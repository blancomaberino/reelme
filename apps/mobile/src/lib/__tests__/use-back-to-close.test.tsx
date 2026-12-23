import { renderHook } from '@testing-library/react-native';

import { fakeBackButton } from '@/test/back-button';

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
let back: ReturnType<typeof fakeBackButton>;
beforeEach(() => {
  mockFocused = true;
  back = fakeBackButton();
});
afterEach(() => jest.restoreAllMocks());

it('closes the overlay and claims the press', () => {
  const onClose = jest.fn();
  renderHook(() => useBackToClose(true, onClose));

  expect(back.press()).toBe(true);
  expect(onClose).toHaveBeenCalledTimes(1);
});

it('lets the press through once the overlay is closed', () => {
  const onClose = jest.fn();
  const { rerender } = renderHook(({ open }: { open: boolean }) => useBackToClose(open, onClose), {
    initialProps: { open: true },
  });
  rerender({ open: false });

  expect(back.press()).toBe(false);
  expect(onClose).not.toHaveBeenCalled();
});

it('does not take the press from a screen on top of it', () => {
  const onClose = jest.fn();
  const { rerender } = renderHook(() => useBackToClose(true, onClose));
  mockFocused = false;
  rerender({});

  expect(back.press()).toBe(false);
  expect(onClose).not.toHaveBeenCalled();
});
