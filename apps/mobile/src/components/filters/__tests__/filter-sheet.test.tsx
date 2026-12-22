import { act, render } from '@testing-library/react-native';
import { DeviceEventEmitter, Keyboard, ScrollView, Text, TextInput } from 'react-native';

import { FilterSheet } from '../filter-sheet';

afterEach(() => jest.restoreAllMocks());

// The body shrinks when the keyboard opens and iOS leaves the field where it was,
// which can be behind the footer.
it('scrolls to the field the keyboard was opened for', () => {
  let shown: () => void = () => {};
  jest.spyOn(Keyboard, 'addListener').mockImplementation((event, listener) => {
    if (event === 'keyboardDidShow') shown = listener as unknown as () => void;
    return DeviceEventEmitter.addListener('unused', () => {});
  });
  const scrollTo = jest.spyOn(ScrollView.prototype as unknown as { scrollTo: () => void }, 'scrollTo');
  jest.spyOn(TextInput.State, 'currentlyFocusedInput').mockReturnValue({
    measureLayout: (_node: unknown, done: (x: number, y: number) => void) => done(0, 420),
  } as never);

  render(
    <FilterSheet visible onClose={jest.fn()} activeCount={0} onClear={jest.fn()}>
      <Text>tags</Text>
    </FilterSheet>,
  );
  act(() => shown());

  expect(scrollTo).toHaveBeenCalledWith({ y: 408, animated: true });
});
