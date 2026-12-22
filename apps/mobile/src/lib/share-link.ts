import { Platform, Share } from 'react-native';

/**
 * Open the OS share sheet with a message and a link.
 *
 * iOS takes the link as its own `url` item. Android's share intent has no such
 * field and RN drops it silently, so there the link has to travel in the text or
 * the person receives a sentence with nothing to open.
 *
 * It only helps as much as the link does. A `reelmap://` one opens for people who
 * have the app, and most chats will not even make it tappable; places have no web
 * page to point at yet, as lists do (T-190).
 */
export function shareLink(message: string, url: string): void {
  void Share.share(Platform.OS === 'android' ? { message: `${message}\n${url}` } : { message, url });
}
