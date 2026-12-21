import { readdirSync, readFileSync } from 'node:fs';
import { join, relative } from 'node:path';

/**
 * A pushed screen has no tab bar under it, so its last control sits behind the
 * home indicator or Android's navigation bar unless the screen asks for the
 * bottom inset (T-143). Jest stubs every inset to 0, so this reads the source.
 */
const APP = join(__dirname, '..', 'app');

/** Full-bleed maps: the map is meant to run under the bar, and nothing is pinned there. */
const FULL_BLEED = ['influencer/[id]/map.tsx', 'offers/index.tsx', 'users/[username]/map.tsx'];

const screens = readdirSync(APP, { recursive: true, encoding: 'utf8' })
  .filter((file) => file.endsWith('.tsx') && !/__tests__|^\(main\)|^\(auth\)|_layout|\+/.test(file))
  .map((file) => ({ file: relative('.', file), source: readFileSync(join(APP, file), 'utf8') }));

it('gives every pushed screen the bottom inset, except the full-bleed maps', () => {
  const topOnly = screens.filter(({ source }) => source.includes("edges={['top']}")).map(({ file }) => file);

  expect(topOnly.sort()).toEqual(FULL_BLEED);
});

it('is looking at the screens it claims to', () => {
  const inset = screens.filter(({ source }) => source.includes("edges={['top', 'bottom']}")).map(({ file }) => file);

  expect(inset).toEqual(expect.arrayContaining(['offers/[id]/redeem.tsx', 'restaurant/verify.tsx']));
});
