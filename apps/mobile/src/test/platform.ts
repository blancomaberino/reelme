import { Platform } from 'react-native';

/**
 * Run the rest of a test as `os`. Undone by `jest.restoreAllMocks()` in an
 * `afterEach`, or by the returned handle where that would reset other mocks.
 */
export function onPlatform(os: 'ios' | 'android'): jest.ReplaceProperty<string> {
  return jest.replaceProperty(Platform, 'OS', os);
}
