import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { act, renderHook } from '@testing-library/react-native';
import AxiosMockAdapter from 'axios-mock-adapter';
import type { ReactNode } from 'react';

import { api } from '@/api/client';
import { useBlockUser, useUnblockUser } from '@/api/hooks/useBlocks';
import { queryKeys } from '@/api/keys';

it.each([
  ['blocking', useBlockUser],
  ['unblocking', useUnblockUser],
])('asks again for my groups after %s somebody in them', async (_what, useHook) => {
  const qc = new QueryClient();
  const mock = new AxiosMockAdapter(api);
  mock.onAny().reply(200, { data: {} });
  qc.setQueryData(queryKeys.list('5'), { id: '5' });
  qc.setQueryData(queryKeys.paymentCards(), []);

  const { result } = renderHook(() => useHook(), {
    wrapper: ({ children }: { children: ReactNode }) => (
      <QueryClientProvider client={qc}>{children}</QueryClientProvider>
    ),
  });
  await act(async () => {
    await result.current.mutateAsync('beto');
  });

  expect(qc.getQueryState(queryKeys.list('5'))?.isInvalidated).toBe(true);
  expect(qc.getQueryState(queryKeys.paymentCards())?.isInvalidated).toBe(false);
  mock.restore();
  qc.clear();
});
