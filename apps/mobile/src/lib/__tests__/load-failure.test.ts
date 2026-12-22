import { AxiosError, AxiosHeaders } from 'axios';

import { NetworkError } from '@/api/types';
import { loadFailure } from '@/lib/load-failure';

const http = (status: number) =>
  new AxiosError('x', undefined, undefined, undefined, {
    status,
    statusText: '',
    data: null,
    headers: {},
    config: { headers: new AxiosHeaders() },
  });

it.each([
  ['a 404', http(404), false, 'notFound'],
  ['a 410', http(410), false, 'notFound'],
  ['a 500', http(500), false, 'error'],
  ['a 429', http(429), false, 'error'],
  ['a request that never arrived', new NetworkError(), false, 'offline'],
  ['a 404 followed by a request parked while offline', http(404), true, 'notFound'],
  ['a 500 followed by a request parked while offline', http(500), true, 'offline'],
  ['a request parked while offline', null, true, 'offline'],
  ['no request at all', null, false, 'notFound'],
])('reads %s', (_name, error, paused, expected) => {
  expect(loadFailure(error, paused)).toBe(expected);
});
