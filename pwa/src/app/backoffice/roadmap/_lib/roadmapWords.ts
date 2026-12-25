import type { Locale } from "@/context/shared/i18n/domain/Locale";
import type { RoadmapModule, RoadmapPhase } from "./roadmap";
import type {
  RoadmapModuleWords,
  RoadmapPhaseCopy,
  RoadmapSubmoduleWords,
} from "./words/roadmapCopy";
import { phase0Words } from "./words/phase0";
import { phase1Words } from "./words/phase1";
import { phase2Words } from "./words/phase2";
import { phase3Words } from "./words/phase3";
import { phase4Words } from "./words/phase4";
import { phase5Words } from "./words/phase5";
import { phase6Words } from "./words/phase6";

export interface RoadmapWords {
  phase(phase: Pick<RoadmapPhase, "code">): RoadmapPhaseCopy;
  module(module: Pick<RoadmapModule, "code">): RoadmapModuleWords;
}

/**
 * How to name the phases and modules of the roadmap in one language. The words are asked for by literal key,
 * one file per phase, so a key nobody holds or nobody reads is refused; a phase or a module nobody named
 * throws rather than drawing a nameless card.
 */
export async function roadmapWords(locale: Locale): Promise<RoadmapWords> {
  const phases: Readonly<Partial<Record<string, RoadmapPhaseCopy>>> = {
    "0": await phase0Words(locale),
    "1": await phase1Words(locale),
    "2": await phase2Words(locale),
    "3": await phase3Words(locale),
    "4": await phase4Words(locale),
    "5": await phase5Words(locale),
    "6": await phase6Words(locale),
  };
  const modules: RoadmapPhaseCopy["modules"] = Object.assign(
    {},
    ...Object.values(phases).map((phase) => phase?.modules),
  );

  return {
    phase({ code }) {
      const words = phases[code];
      if (words === undefined) throw new Error(`No words for the roadmap phase ${code}.`);
      return words;
    },
    module({ code }) {
      const words = modules[code];
      if (words === undefined) throw new Error(`No words for the roadmap module ${code}.`);
      return words;
    },
  };
}

/** The words of one submodule, which its module has to hold. */
export function submoduleWords(module: RoadmapModuleWords, id: string): RoadmapSubmoduleWords {
  const words = module.submodules[id];
  if (words === undefined) {
    throw new Error(`No words for the submodule ${id} of the roadmap module ${module.name}.`);
  }
  return words;
}
