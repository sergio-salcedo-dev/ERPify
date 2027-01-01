import type { ResourceListCopy } from "@/context/shared/resource/application/ResourceListCopy";

interface EntityNouns {
  entitySingular: string;
  entityPlural: string;
}

function capitalize(word: string): string {
  return word.length === 0 ? word : word[0].toUpperCase() + word.slice(1);
}

/** Plain English sentences for a list under test. */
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
    bulkUnknown: () => "It is not known whether every deletion was carried out",
    selected: (count) => `${count} selected`,
    selectionCleared: () => "Selection cleared",
    refreshed: () => "List refreshed",
  };
}
