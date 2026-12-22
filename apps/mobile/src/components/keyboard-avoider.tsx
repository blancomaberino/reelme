import type { ReactNode } from 'react';
import { KeyboardAvoidingView, type StyleProp, StyleSheet, type ViewStyle } from 'react-native';

type Props = {
  children: ReactNode;
  style?: StyleProp<ViewStyle>;
};

/**
 * The app's one keyboard-avoidance idiom (T-144). Every form and sheet with a
 * text field uses this, never `KeyboardAvoidingView` directly.
 *
 * `padding` on BOTH platforms. Android used to be left to the window's own
 * resize (`behavior={undefined}`), but edge-to-edge turned that off: the window
 * keeps its height, and the keyboard covers whatever is at the bottom of it.
 *
 * No `keyboardVerticalOffset`, on purpose. RN compares the keyboard's position
 * on the SCREEN with this view's position inside its PARENT, so the two only
 * agree when that parent starts at the top of the window. Mount it as a direct
 * child of a screen's root `SafeAreaView`, or as the root of a `Modal`, and any
 * header above it is already counted. Nested deeper it would under-avoid by the
 * parent's own offset; move it up rather than guess a number.
 */
export function KeyboardAvoider({ children, style }: Props) {
  return (
    <KeyboardAvoidingView behavior="padding" style={[styles.fill, style]}>
      {children}
    </KeyboardAvoidingView>
  );
}

const styles = StyleSheet.create({ fill: { flex: 1 } });
