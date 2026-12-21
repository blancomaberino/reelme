import { suggestUsername } from '@/lib/suggest-username';

it.each([
  ['Marta Gómez', 'martagomez'],
  ['  Ñandú_7 ', 'nandu_7'],
  ['Al', ''], // too short to be valid
  ['山田太郎', ''], // nothing the API would accept
  ['a'.repeat(40), 'a'.repeat(30)],
])('from %p suggests %p', (name, username) => {
  expect(suggestUsername(name)).toBe(username);
});
