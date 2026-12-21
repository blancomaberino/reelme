import { dateProblem, displayToIso, isoToDisplay, maskDate } from '@/lib/date-input';

it.each([
  ['2', '2'],
  ['200', '20/0'],
  ['20/05/', '20/05'], // backspacing over a slash must not put it back
  ['20051990', '20/05/1990'],
  ['200519901', '20/05/1990'],
  ['1990-05-20', '20/05/1990'], // autofill and paste
])('masks %p as %p', (raw, shown) => {
  expect(maskDate(raw)).toBe(shown);
});

it.each([
  ['20/05/1990', '1990-05-20'],
  ['29/02/2000', '2000-02-29'],
  ['29/02/2001', null],
  ['31/02/1990', null],
  ['05/20/1990', null],
  ['20/05/19', null],
  ['', null],
])('reads %p as %p', (shown, iso) => {
  expect(displayToIso(shown)).toBe(iso);
});

it('shows nothing for a missing date', () => {
  expect(isoToDisplay(null)).toBe('');
  expect(isoToDisplay('1990-05-20T00:00:00Z')).toBe('20/05/1990');
});

it.each([
  ['20/05/1990', null],
  ['20/05/19', 'common.dateIncomplete'],
  ['', 'common.dateIncomplete'],
  ['31/02/1990', 'common.dateInvalid'],
])('says what is wrong with %p: %p', (shown, problem) => {
  expect(dateProblem(shown)).toBe(problem);
});
