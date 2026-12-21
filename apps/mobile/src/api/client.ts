// axios exposes create/interceptors as members of the default export.
/* eslint-disable import/no-named-as-default-member */
import axios, { AxiosError, AxiosHeaders } from 'axios';
import { router } from 'expo-router';

import { useMapStore } from '@/stores/map';
import { useSessionStore } from '@/stores/session';
import { useSettingsStore } from '@/stores/settings';
import { useUiStore } from '@/stores/ui';
import { useViewportStore } from '@/stores/viewport';

import { resetClientCache } from './query-client';
import { clearToken, getToken } from './token';
import { AgeRestrictedError, EmailNotVerifiedError, NetworkError, ValidationError, type FieldErrors } from './types';

type ApiErrorEnvelope = {
  error?: { code?: string; message?: string; details?: Record<string, string[] | string | number> };
};

const baseURL = `${process.env.EXPO_PUBLIC_API_URL ?? ''}/api/v1`;

export const api = axios.create({
  baseURL,
  headers: { Accept: 'application/json' },
});

// Attach the bearer token ONLY to same-origin API calls (relative URLs). An
// absolute URL would override baseURL and leak the token to another host.
// The pattern mirrors axios's own isAbsoluteURL: the scheme is optional, so a
// protocol-relative `//host` also counts as absolute (and skips baseURL).
api.interceptors.request.use(async (config) => {
  const isRelative = !/^([a-z][a-z\d+\-.]*:)?\/\//i.test(config.url ?? '');
  if (isRelative) {
    const headers = AxiosHeaders.from(config.headers);
    // Tells the API which locale to localize tag labels (etc.) to (ADR-084 #2).
    headers.set('Accept-Language', useSettingsStore.getState().locale);
    const token = await getToken();
    if (token) {
      headers.set('Authorization', `Bearer ${token}`);
    }
    config.headers = headers;
  }
  return config;
});

api.interceptors.response.use(
  (response) => {
    // A successful request means we're no longer throttled — clear the sticky flag.
    if (useUiStore.getState().rateLimited) {
      useUiStore.getState().setRateLimited(false);
    }
    return response;
  },
  async (error: AxiosError<ApiErrorEnvelope>) => {
    // Scrub the bearer token from the error so it can never travel to a logger
    // or crash reporter attached later (the error object outlives this handler).
    let sentToken = false;
    if (error.config?.headers) {
      const headers = AxiosHeaders.from(error.config.headers);
      sentToken = headers.has('Authorization');
      headers.delete('Authorization');
      error.config.headers = headers;
    }

    const status = error.response?.status;
    const url = error.config?.url ?? '';
    const isAuthPath = url.startsWith('/auth/'); // never self-trigger on login/register/logout

    const unauthorized = status === 401 && !isAuthPath;

    // Asked by what the request carried, not by who is signed in now: a cold start
    // may hold a token it could not check yet, and a guest's request may come back
    // after they signed in. A session that lost its token is over too.
    const sessionEnded = sentToken || (useSessionStore.getState().status !== 'guest' && !(await getToken()));
    if (unauthorized && !sessionEnded) {
      // No session ended, so there is nothing to tear down. Doing something that
      // needs an account asks for one; reading something that does must not throw
      // a guest out of the screen they were looking at.
      if ((error.config?.method ?? 'get').toLowerCase() !== 'get') {
        router.push('/(auth)/login');
      }
    } else if (unauthorized) {
      // Capture before clear() flips the status to 'guest'.
      const bootstrapping = useSessionStore.getState().status === 'loading';
      await clearToken();
      useSessionStore.getState().clear();
      // A list of that account must not stay as the guest map's scope.
      useMapStore.getState().clearFilters();
      // Nor their banks and last map position, as when they sign out. Each on its
      // own: storage that fails must not keep the cache below from being wiped.
      await useSettingsStore.getState().clearMyCards().catch(() => undefined);
      await useViewportStore.getState().clear().catch(() => undefined);
      // The cache holds this account's private collection (T-103) — a revoked
      // session must not leave it in memory for the next user to see, nor on
      // disk for the next launch to rehydrate.
      await resetClientCache();
      // During bootstrap the root-layout gate + index own navigation; redirecting
      // here would race them (login vs welcome). Only redirect a live session.
      if (!bootstrapping) {
        router.replace('/(auth)/login');
      }
    }

    // The signup age gate (T-113). Checked BEFORE the generic 422 branch below:
    // `age_restricted` is a 422 whose details are `{minimum_age, field}`, not
    // per-field message arrays, so the generic mapping would turn it into
    // nonsense field errors like `minimum_age: "13"` and the screen would show
    // the user a stray number instead of a reason.
    if (status === 422 && error.response?.data?.error?.code === 'age_restricted') {
      const minimum = Number(error.response?.data?.error?.details?.minimum_age);
      // Only a sane positive integer becomes the typed error. A missing or
      // corrupt value used to fall back to 0, which the screen renders as
      // "You need to be at least 0 to use Reelmap." — a nonsense sentence
      // shown to a real person at signup. Anything else drops through to the
      // generic 422 path, which says something true instead.
      if (Number.isInteger(minimum) && minimum > 0) {
        return Promise.reject(new AgeRestrictedError(minimum));
      }
    }

    if (status === 422) {
      const details = error.response?.data?.error?.details ?? {};
      const fields: FieldErrors = {};
      for (const [key, value] of Object.entries(details)) {
        fields[key] = Array.isArray(value) ? value[0] : String(value);
      }
      return Promise.reject(new ValidationError(fields, error.response?.data?.error?.message));
    }

    // A 429 raises the global "slow down" banner — EXCEPT the daily quota,
    // which is also a 429 and wants the opposite advice. Slowing down does not
    // help somebody who is out until midnight, and the banner would contradict
    // the screen telling them when they get more.
    if (status === 429 && error.response?.data?.error?.code !== 'daily_quota_exceeded') {
      useUiStore.getState().setRateLimited(true);
    }

    // Unconfirmed email at login (T-066): surface a typed error so the screen
    // can route to the verify flow prefilled with the account's email.
    if (status === 403 && error.response?.data?.error?.code === 'email_not_verified') {
      const email = String(error.response?.data?.error?.details?.email ?? '');
      return Promise.reject(new EmailNotVerifiedError(email));
    }

    // No response at all — the request never reached the API (T-103). Surface a
    // typed error so a screen can say "you're offline" rather than the generic
    // failure copy. `ERR_CANCELED` is an aborted request, not a dead network.
    if (!error.response && error.code !== 'ERR_CANCELED') {
      return Promise.reject(new NetworkError(error.message));
    }

    return Promise.reject(error);
  },
);
