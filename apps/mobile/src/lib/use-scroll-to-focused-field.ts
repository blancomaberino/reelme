import { useEffect, useRef } from 'react';
import { Keyboard, type ScrollView, TextInput, type View } from 'react-native';

import { space } from '@/theme/tokens';

/**
 * Scrolls a sheet's body to the field the keyboard was opened for. The keyboard
 * shrinks the body from below and iOS does not follow the field, which can end up
 * behind the footer.
 *
 * `scroll` goes on the ScrollView and `content` on the one View inside it. `above`
 * is what stays visible over the field, such as its label.
 */
export function useScrollToFocusedField(visible: boolean, above: number = space.sm) {
  const scroll = useRef<ScrollView>(null);
  const content = useRef<View>(null);

  useEffect(() => {
    if (!visible) return;
    const sub = Keyboard.addListener('keyboardDidShow', () => {
      if (!content.current) return;
      TextInput.State.currentlyFocusedInput()?.measureLayout(content.current, (_x, y) =>
        scroll.current?.scrollTo({ y: Math.max(0, y - above), animated: true }),
      );
    });
    return () => sub.remove();
  }, [visible, above]);

  return { scroll, content };
}
