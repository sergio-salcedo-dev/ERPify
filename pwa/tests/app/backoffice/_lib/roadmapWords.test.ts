import { describe, expect, it, vi } from "vitest";
import { PlannedModules } from "@/app/backoffice/_lib/plannedModules";
import { roadmapModule, roadmapPhases } from "@/app/backoffice/roadmap/_lib/roadmap";
import { roadmapWords } from "@/app/backoffice/roadmap/_lib/roadmapWords";
import { Locale, SUPPORTED_LOCALES } from "@/context/shared/i18n/domain/Locale";

vi.mock("next-intl/server", () => import("../../../_intlServer"));

const MODULES = roadmapPhases.flatMap((phase) => phase.modules);

const SHOWN_CODES = new Set(
  Object.values(PlannedModules).flatMap((module) =>
    "roadmapCode" in module ? [module.roadmapCode] : [],
  ),
);

describe("the words of a roadmap module", () => {
  it("are there for every module, so the roadmap page draws no nameless card", async () => {
    const wordsOf = await roadmapWords(Locale.EN);

    expect(MODULES.length).toBeGreaterThan(30);
    for (const each of MODULES) {
      const { name, userNeeds } = wordsOf(each);
      expect(name, each.code).not.toBe("");
      expect(userNeeds.length, each.code).toBeGreaterThan(0);
    }
  });

  it("come from the catalogue for every module a planned page shows, and only from it", async () => {
    const english = await roadmapWords(Locale.EN);
    const spanish = await roadmapWords(Locale.ES);

    expect(SHOWN_CODES.size).toBeGreaterThan(10);
    for (const code of SHOWN_CODES) {
      const shown = roadmapModule(code);
      if (shown === undefined) throw new Error(`No module ${code}`);
      expect(shown.name, code).toBeUndefined();
      expect(spanish(shown).name, code).not.toBe(english(shown).name);
      expect(spanish(shown).userNeeds, code).toHaveLength(english(shown).userNeeds.length);
    }
  });

  it.each(SUPPORTED_LOCALES)("refuse a module nobody named, in %s", async (locale) => {
    const wordsOf = await roadmapWords(locale);
    const [first] = MODULES.filter(({ name }) => name === undefined);
    if (first === undefined) throw new Error("No module is named by the catalogue");

    expect(() => wordsOf({ ...first, code: "99.9" })).toThrow("99.9");
  });
});
