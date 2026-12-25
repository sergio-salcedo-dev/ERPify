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
  selected: (count: number) => string;
  selectionCleared: () => string;
  refreshed: () => string;
}

export interface EntityNouns {
  /** Singular entity noun (e.g. "user"). */
  entitySingular: string;
  /** Plural entity noun (e.g. "users"). */
  entityPlural: string;
}

function capitalize(word: string): string {
  return word.length === 0 ? word : word[0].toUpperCase() + word.slice(1);
}

/** The English sentences for a list whose surface has no catalogue of its own. */
export function englishResourceListCopy({
  entitySingular,
  entityPlural,
}: EntityNouns): ResourceListCopy {
  return {
    deleted: () => `${capitalize(entitySingular)} deleted`,
    deletedMany: (count) => `${count} ${count === 1 ? entitySingular : entityPlural} deleted`,
    bulkBlocked: () => `Couldn't delete ${entityPlural} — see error details`,
    bulkPartial: () => `Some ${entityPlural} could not be deleted`,
    bulkPartialDetail: (failed, total) =>
      `${failed} of ${total} could not be deleted. See error details.`,
    selected: (count) => `${count} selected`,
    selectionCleared: () => "Selection cleared",
    refreshed: () => "List refreshed",
  };
}
