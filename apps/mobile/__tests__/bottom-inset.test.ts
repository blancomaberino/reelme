import { readdirSync, readFileSync } from 'node:fs';
import { join } from 'node:path';

/**
 * A pushed screen has no tab bar under it, so its last control sits behind the
 * home indicator or Android's navigation bar unless the screen asks for the
 * bottom inset (T-143). Jest stubs every inset to 0, so this reads the source.
 */
const APP = join(__dirname, '..', 'app');

/** Not the bottom inset on the root, and why each is right. */
const EXCEPTIONS = [
  'groups/index.tsx', // ListIndex takes it, below
  'index.tsx', // only redirects
  'influencer/[id]/map.tsx', // full-bleed map, nothing pinned to the bottom
  'lists/index.tsx', // ListIndex takes it, below
  'offers/index.tsx', // map or list: the list takes it, the map insets its own card
  'users/[username]/map.tsx', // full-bleed map, nothing pinned to the bottom
];

const screens = readdirSync(APP, { recursive: true, encoding: 'utf8' }).filter(
  (file) => file.endsWith('.tsx') && !/__tests__|^\(main\)|^\(auth\)|_layout|\+/.test(file),
);

it('gives every pushed screen the bottom inset, except the ones that say why not', () => {
  const without = screens.filter(
    (file) => !readFileSync(join(APP, file), 'utf8').includes("edges={['top', 'bottom']}"),
  );

  expect(without.sort()).toEqual(EXCEPTIONS);
});

it('gives it to the lists and the groups, which are one component', () => {
  for (const file of ['groups/index.tsx', 'lists/index.tsx']) {
    expect(readFileSync(join(APP, file), 'utf8')).toMatch(/return <ListIndex kind="\w+" \/>;/);
  }
  const shared = join(APP, '..', 'src/components/lists/list-index.tsx');
  expect(readFileSync(shared, 'utf8')).toContain("edges={['top', 'bottom']}");
});
