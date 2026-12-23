import { act, render, screen } from '@testing-library/react-native';
import { DeviceEventEmitter, Keyboard, StyleSheet, Text } from 'react-native';

import { KeyboardAvoider } from '@/components/keyboard-avoider';
import { onPlatform } from '@/test/platform';

const WINDOW = 800;
const KEYBOARD_TOP = 500;

afterEach(() => jest.restoreAllMocks());

/** Lay the view out full height, raise the keyboard, and return the room it makes. */
async function paddingWithKeyboard(platform: 'ios' | 'android'): Promise<unknown> {
  onPlatform(platform);
  const listeners: Record<string, (event: unknown) => void> = {};
  jest.spyOn(Keyboard, 'addListener').mockImplementation(((name: string, cb: (event: unknown) => void) => {
    listeners[name] = cb;
    return DeviceEventEmitter.addListener(`unused-${name}`, () => {});
  }) as never);

  render(
    <KeyboardAvoider>
      <Text>form</Text>
    </KeyboardAvoider>,
  );

  const event = {
    duration: 0,
    easing: 'keyboard',
    endCoordinates: { screenX: 0, screenY: KEYBOARD_TOP, width: 400, height: WINDOW - KEYBOARD_TOP },
  };
  await act(async () => {
    screen.root.props.onLayout({
      persist: () => {},
      nativeEvent: { layout: { x: 0, y: 0, width: 400, height: WINDOW } },
    });
  });
  await act(async () => {
    (listeners.keyboardWillShow ?? listeners.keyboardDidShow)?.(event);
  });

  return StyleSheet.flatten(screen.root.props.style).paddingBottom;
}

// Android was the broken side: `behavior={undefined}` made no room at all there.
it.each(['ios', 'android'] as const)('makes room for the keyboard on %s', async (platform) => {
  expect(await paddingWithKeyboard(platform)).toBe(WINDOW - KEYBOARD_TOP);
});
