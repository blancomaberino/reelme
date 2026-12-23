import { ListIndex } from '@/components/lists/list-index';

/** The viewer's own place lists (T-062), reachable from Profile. */
export default function ListsScreen() {
  return <ListIndex kind="personal" />;
}
