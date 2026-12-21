import { Share } from 'react-native';

import { onPlatform } from '@/test/platform';

import { shareLink } from '../share-link';

let share: jest.SpyInstance;

beforeEach(() => {
  share = jest.spyOn(Share, 'share').mockResolvedValue({ action: 'sharedAction' });
});
afterEach(() => jest.restoreAllMocks());

it('puts the link in the text on Android, which drops `url`', () => {
  onPlatform('android');
  shareLink('Mirá este lugar', 'https://example.test/p/bar');

  expect(share).toHaveBeenCalledWith({ message: 'Mirá este lugar\nhttps://example.test/p/bar' });
});

it('sends the link once on iOS, as its own item', () => {
  onPlatform('ios');
  shareLink('Mirá este lugar', 'https://example.test/p/bar');

  expect(share).toHaveBeenCalledWith({ message: 'Mirá este lugar', url: 'https://example.test/p/bar' });
});
