/**
 * Runs writes one at a time, in the order they were asked for. What a sign-out
 * deletes must stay deleted: without this, a write still on its way can land after
 * the delete and leave one person's data for the next one on the phone. One queue
 * per key, so a slow one does not hold the others.
 */
export function createWriteQueue(): <T>(write: () => Promise<T>) => Promise<T> {
  let last: Promise<unknown> = Promise.resolve();

  return (write) => {
    const done = last.then(write);
    // One that fails must not stop those behind it.
    last = done.catch(() => undefined);
    return done;
  };
}
