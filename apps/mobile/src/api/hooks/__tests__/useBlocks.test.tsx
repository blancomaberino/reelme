import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { act, renderHook } from '@testing-library/react-native';
import AxiosMockAdapter from 'axios-mock-adapter';
import type { ReactNode } from 'react';

import { api } from '@/api/client';
import { useBlockUser } from '@/api/hooks/useBlocks';
import { queryKeys } from '@/api/keys';

it('asks again for my groups after blocking somebody, who is now out of them', async () => {
  const qc = new QueryClient();
  const mock = new AxiosMockAdapter(api);
  mock.onAny().reply(200, { data: {} });
  qc.setQueryData(queryKeys.list('5'), { id: '5' });
  qc.setQueryData(queryKeys.paymentCards(), []);

  const { result } = renderHook(() => useBlockUser(), {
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
