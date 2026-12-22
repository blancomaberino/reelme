import { useFocusEffect } from 'expo-router';
import { useCallback } from 'react';
import { BackHandler } from 'react-native';

/**
 * Android's back button/gesture closes an open overlay before it leaves the
 * screen. For overlays that are NOT a RN `Modal` (which has `onRequestClose`
 * for this), such as the map's preview sheet.
 *
 * Tied to focus because a tab stays mounted behind the others: a sheet left
 * open on the map must not swallow the back press of the screen on top of it.
 * iOS has no back button and never emits the event.
 */
export function useBackToClose(open: boolean, onClose: () => void): void {
  useFocusEffect(
    useCallback(() => {
      if (!open) return;

      const subscription = BackHandler.addEventListener('hardwareBackPress', () => {
        onClose();
        return true;
      });

      return () => subscription.remove();
    }, [open, onClose]),
  );
}
