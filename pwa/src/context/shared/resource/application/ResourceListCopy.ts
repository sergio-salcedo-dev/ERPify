/**
 * What a list says about its own actions: the toasts and the two live-region announcements.
 *
 * The page writes every sentence, because a sentence built here from an entity noun agrees with it in
 * one language only — in Spanish the participle, the article and the plural all follow the noun's
 * gender. The list decides which sentence and with what numbers.
 */
export interface ResourceListCopy {
  /** One row was deleted. */
  deleted: () => string;
  /** A bulk delete removed `count` rows. */
  deletedMany: (count: number) => string;
  /** A bulk delete was refused before anything was sent. */
  bulkBlocked: () => string;
  /** A bulk delete removed some rows and not others, and how many it left. */
  bulkPartial: () => string;
  bulkPartialDetail: (failed: number, total: number) => string;
  /** A bulk delete left at least one row nobody can say was deleted. */
  bulkUnknown: () => string;
  selected: (count: number) => string;
  selectionCleared: () => string;
  refreshed: () => string;
}
