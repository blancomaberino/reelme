import { readdirSync, readFileSync } from 'node:fs';
import { join } from 'node:path';

/**
 * `keyboard-avoider.test.tsx` proves the wrapper works; this proves the forms use
 * it (T-144). Jest has no layout, so it reads the source.
 */
const ROOT = join(__dirname, '..');

const files = ['app', 'src']
  .flatMap((dir) => readdirSync(join(ROOT, dir), { recursive: true, encoding: 'utf8' }).map((f) => join(dir, f)))
  .filter((file) => file.endsWith('.tsx') && !file.includes('__tests__'))
  .map((file) => ({ file, source: readFileSync(join(ROOT, file), 'utf8') }));

const FIELD = /<Text(Input|Field)\b/;
const WRAPPER = /<(KeyboardAvoider|SheetShell|FilterSheet|AuthScreenLayout)\b/;

/** Has a text field and no wrapper of its own, and why that is right. */
const EXCEPTIONS = [
  'app/(main)/search.tsx', // field at the top; dragging the list closes the keyboard
  'app/(main)/tonight.tsx', // the same
  'src/components/filters/tag-autocomplete.tsx', // inside FilterSheet
  'src/components/place/my-tags.tsx', // inside the place page
  'src/components/place/review-composer.tsx', // inside the place page
  'src/components/share/review/confidence-field.tsx', // inside the share review
  'src/components/share/review/dish-editor.tsx', // inside the share review
  'src/components/text-field.tsx', // the field itself
];

it('wraps every form with a text field, except the ones that say why not', () => {
  const bare = files
    .filter(({ source }) => FIELD.test(source))
    .filter(({ source }) => !WRAPPER.test(source))
    .map(({ file }) => file);

  expect(bare.sort()).toEqual(EXCEPTIONS);
});

it.each(['app/place/[slug].tsx', 'app/shares/[id]/review.tsx'])('wraps %s, whose fields are in its children', (file) => {
  expect(files.find((f) => f.file === file)?.source).toContain('<KeyboardAvoider');
});

it('does not swallow the first tap on a button the keyboard was moved away from', () => {
  // RN's default closes the keyboard and drops the press.
  const swallowing = files
    .filter(({ source }) => FIELD.test(source) || WRAPPER.test(source))
    .filter(({ source }) => /<(ScrollView|FlatList|FlashList)\b/.test(source))
    .filter(({ source }) => !source.includes('keyboardShouldPersistTaps="handled"'))
    .map(({ file }) => file);

  expect(swallowing).toEqual([]);
});
