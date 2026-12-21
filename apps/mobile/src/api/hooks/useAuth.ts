import { useMutation, useQueryClient } from '@tanstack/react-query';
import * as Device from 'expo-device';

import { unregisterPush } from '@/notifications/push';
import { useSessionStore } from '@/stores/session';

import { api } from '../client';
import { queryKeys } from '../keys';
import { clearLocalSession } from '../local-session';
import { setToken } from '../token';
import { type AuthResponse, type LoginResponse, isTwoFactorChallenge, TwoFactorRequiredError } from '../types';

export type RegisterInput = {
  name: string;
  username: string;
  email: string;
  password: string;
  /** Checked by the API and discarded — never stored (T-113). */
  date_of_birth: string;
};
export type LoginInput = { email: string; password: string };

// The API issues one token per device and revokes a same-named token, so a
// stable device_name is required by the register/login contract (03 §2.1).
// Exported because the 2FA challenge (T-068) also mints a session and must use
// the SAME name — a different one would leave the pre-2FA token alive on this
// device instead of replacing it.
export function deviceName(): string {
  return Device.deviceName ?? 'mobile';
}

async function authenticate(path: string, body: Record<string, unknown>): Promise<AuthResponse> {
  const { data } = await api.post<{ data: LoginResponse }>(path, { ...body, device_name: deviceName() });

  // A 2FA account gets a challenge, not a session (T-068). Surface it as a
  // typed error rather than letting a token-less payload reach
  // `onAuthenticated`, which would persist `undefined` as the credential.
  if (isTwoFactorChallenge(data.data)) {
    throw new TwoFactorRequiredError(data.data.challenge_token);
  }

  return data.data;
}

/** Every way to sign in ends here, the two-factor challenge included. */
export async function onAuthenticated(qc: ReturnType<typeof useQueryClient>, { token, user }: AuthResponse) {
  await setToken(token);
  useSessionStore.getState().setUser(user);
  // What a guest was browsing carries nothing of this account; the screens below
  // the sign-in ask again.
  void qc.invalidateQueries();
  qc.setQueryData(queryKeys.me, user);
}

export function useRegister() {
  const qc = useQueryClient();
  return useMutation({
    mutationFn: (input: RegisterInput) => authenticate('/auth/register', input),
    onSuccess: (res) => onAuthenticated(qc, res),
  });
}

export function useLogin() {
  const qc = useQueryClient();
  return useMutation({
    mutationFn: (input: LoginInput) => authenticate('/auth/login', input),
    onSuccess: (res) => onAuthenticated(qc, res),
  });
}

export type VerifyEmailInput = { email: string; code: string };

/** Confirm the account with the emailed 6-digit code, then log in (T-066). */
export function useVerifyEmail() {
  const qc = useQueryClient();
  return useMutation({
    mutationFn: (input: VerifyEmailInput) => authenticate('/auth/verify-email', input),
    onSuccess: (res) => onAuthenticated(qc, res),
  });
}

/** Re-send the email confirmation code (T-066). Always resolves (no enumeration). */
export function useResendVerification() {
  return useMutation({
    mutationFn: (email: string) => api.post('/auth/resend-verification', { email }),
  });
}

export function useLogout() {
  const qc = useQueryClient();
  return useMutation({
    // Clear locally even if the network call fails (device may be offline).
    mutationFn: async () => {
      // Unregister this device's push token FIRST — the DELETE is authed, so it
      // must run before the token is revoked, else this install keeps receiving
      // the previous user's pushes (T-027).
      await unregisterPush();
      try {
        await api.post('/auth/logout');
      } catch {
        // ignore — we clear the session regardless
      }
    },
    onSuccess: () => clearLocalSession(qc),
  });
}
