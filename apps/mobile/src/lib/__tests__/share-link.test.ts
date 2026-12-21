import { Platform, Share } from 'react-native';

import { shareLink } from '../share-link';

const os = Object.getOwnPropertyDescriptor(Platform, 'OS');
let share: jest.SpyInstance;

beforeEach(() => {
  share = jest.spyOn(Share, 'share').mockResolvedValue({ action: 'sharedAction' });
});
afterEach(() => {
  if (os) Object.defineProperty(Platform, 'OS', os);
  share.mockRestore();
});

const on = (value: string) => Object.defineProperty(Platform, 'OS', { value, configurable: true });

it('puts the link in the text on Android, which drops `url`', () => {
  on('android');
  shareLink('Mirá este lugar', 'https://example.test/p/bar');

  expect(share).toHaveBeenCalledWith({ message: 'Mirá este lugar\nhttps://example.test/p/bar' });
});

it('sends the link once on iOS, as its own item', () => {
  on('ios');
  shareLink('Mirá este lugar', 'https://example.test/p/bar');

  expect(share).toHaveBeenCalledWith({ message: 'Mirá este lugar', url: 'https://example.test/p/bar' });
});
