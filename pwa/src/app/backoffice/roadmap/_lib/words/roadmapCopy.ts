export interface RoadmapSubmoduleWords {
  name: string;
  /** Short clarifier shown as a muted note: where the evidence lives, or what is still missing. */
  note?: string;
}

export interface RoadmapModuleWords {
  name: string;
  /** What "done" means for this module, one line (engineering view). */
  objective: string;
  /** What a user expects ERPify to solve here — the needs this module covers. */
  userNeeds: readonly string[];
  /** By the submodule's id. */
  submodules: Readonly<Partial<Record<string, RoadmapSubmoduleWords>>>;
}

/** Everything one phase says, its modules by code. */
export interface RoadmapPhaseCopy {
  label: string;
  summary: string;
  modules: Readonly<Partial<Record<string, RoadmapModuleWords>>>;
}
