import { act } from '@testing-library/react-native';
import { BackHandler } from 'react-native';

type Handler = () => boolean | null | undefined;

/**
 * Stand in for Android's back button. `press` asks the newest subscriber first,
 * as the OS does, and says whether anyone claimed the press. Undone by
 * `jest.restoreAllMocks()`.
 */
export function fakeBackButton(): { press: () => boolean } {
  let handlers: Handler[] = [];
  jest.spyOn(BackHandler, 'addEventListener').mockImplementation((_name, listener) => {
    const handler = listener as Handler;
    handlers.push(handler);
    return { remove: () => void (handlers = handlers.filter((h) => h !== handler)) };
  });

  return {
    press: () => {
      let claimed = false;
      act(() => {
        claimed = [...handlers].reverse().some((h) => h() === true);
      });
      return claimed;
    },
  };
}
