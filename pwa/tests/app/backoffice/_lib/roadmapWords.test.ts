import { describe, expect, it, vi } from "vitest";
import { roadmapPhases } from "@/app/backoffice/roadmap/_lib/roadmap";
import { roadmapWords, submoduleWords } from "@/app/backoffice/roadmap/_lib/roadmapWords";
import { Locale, SUPPORTED_LOCALES } from "@/context/shared/i18n/domain/Locale";
import { CATALOGUES } from "@/context/shared/i18n/infrastructure/catalogues";

vi.mock("next-intl/server", () => import("../../../_intlServer"));

const MODULES = roadmapPhases.flatMap((phase) => phase.modules);

describe("the words of the roadmap", () => {
  it.each(SUPPORTED_LOCALES)("name every phase, module and submodule in %s", async (locale) => {
    const words = await roadmapWords(locale);

    expect(MODULES.length).toBeGreaterThan(30);
    for (const phase of roadmapPhases) {
      expect(words.phase(phase).label, phase.code).not.toBe("");
      expect(words.phase(phase).summary, phase.code).not.toBe("");
    }
    for (const each of MODULES) {
      const spoken = words.module(each);
      expect(spoken.name, each.code).not.toBe("");
      expect(spoken.objective, each.code).not.toBe("");
      expect(spoken.userNeeds.length, each.code).toBeGreaterThan(0);
      for (const { id } of each.submodules) {
        expect(submoduleWords(spoken, id).name, `${each.code} ${id}`).not.toBe("");
      }
    }
  });

  it("are held for what the data declares and for nothing else", async () => {
    const words = await roadmapWords(Locale.EN);

    for (const phase of roadmapPhases) {
      expect(Object.keys(words.phase(phase).modules).sort()).toEqual(
        phase.modules.map(({ code }) => code).sort(),
      );
    }
    for (const each of MODULES) {
      const ids = each.submodules.map(({ id }) => id);
      expect(new Set(ids).size, each.code).toBe(ids.length);
      expect(Object.keys(words.module(each).submodules).sort(), each.code).toEqual(ids.sort());
    }
  });

  it.each(SUPPORTED_LOCALES)(
    "are the ones the catalogue holds under that id, in %s",
    async (locale) => {
      const words = await roadmapWords(locale);
      const held = Object.values(CATALOGUES[locale].roadmap.modules);

      expect(new Set(held.map(({ name }) => name)).size).toBe(held.length);
      for (const each of MODULES) {
        const spoken = words.module(each);
        const catalogued = held.find(({ name }) => name === spoken.name);

        expect(spoken.objective, each.code).toBe(catalogued?.objective);
        expect(spoken.userNeeds, each.code).toEqual(Object.values(catalogued?.needs ?? {}));
        expect(spoken.submodules, each.code).toEqual(catalogued?.submodules);
      }
    },
  );

  it("are not English under another name", async () => {
    const english = await roadmapWords(Locale.EN);
    const spanish = await roadmapWords(Locale.ES);

    for (const each of MODULES) {
      const [en, es] = [english.module(each), spanish.module(each)];
      expect(es.name, each.code).not.toBe(en.name);
      expect(es.objective, each.code).not.toBe(en.objective);
      expect(es.userNeeds, each.code).toHaveLength(en.userNeeds.length);
      expect(
        es.userNeeds.filter((need) => en.userNeeds.includes(need)),
        each.code,
      ).toEqual([]);
    }
  });

  it.each(SUPPORTED_LOCALES)("refuse what nobody named, in %s", async (locale) => {
    const words = await roadmapWords(locale);

    expect(() => words.phase({ code: "9" })).toThrow("9");
    expect(() => words.module({ code: "99.9" })).toThrow("99.9");
    expect(() => submoduleWords(words.module({ code: "0.1" }), "unheardOf")).toThrow("unheardOf");
  });
});
