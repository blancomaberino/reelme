import { redirectSystemPath } from '../../../app/+native-intent';

jest.mock('expo-share-intent', () => ({ getShareExtensionKey: () => 'reelmapShareKey' }));

it('sends the iOS share extension’s own link to the root', () => {
  expect(redirectSystemPath({ path: 'reelmap://dataUrl=reelmapShareKey?nonce=1#weburl', initial: true })).toBe('/');
});

// Android delivers a share as an intent extra, never as a path, so every path
// that reaches this hook there is a real deep link and must survive untouched.
it.each([
  ['a cold start with no link', '', true],
  ['a push target', '/shares/12/status', true],
  ['a shared list, warm', 'reelmap://list/pizza-mvd', false],
])('leaves %s alone', (_name, path, initial) => {
  expect(redirectSystemPath({ path, initial })).toBe(path);
});
