import { readFileSync } from "node:fs";
import { describe, expect, it } from "vitest";
import { SUPPORTED_LOCALES } from "@/context/shared/i18n/domain/Locale";
import { browserMessages } from "@/context/shared/i18n/infrastructure/browserMessages";
import { CATALOGUES } from "@/context/shared/i18n/infrastructure/catalogues";
import { relativeToPwa, sourceFiles, SRC_ROOT } from "./_catalogues";

/**
 * The root layout withholds from the browser the namespaces only Server Components read. A component that
 * runs in the browser and asks for one would show its keys, and only on the page that mounts it. What can run
 * there asks through a hook, so every namespace a hook names has to be among the messages handed over; a
 * withheld one is read with `getTranslations`, which the browser cannot call.
 *
 * It reads the source: a Server Component that asks for a withheld namespace through the hook is refused too,
 * though it would find its words. That a namespace handed over is read by no one in the browser is not
 * something it reports.
 */
const HOOK = /\buse(?:Surface)?Translations\(\s*(?:["'`]([^"'`]*)["'`])?/g;

/** The namespaces the hooks of a source ask for; `""` for one that names none, which reaches them all. */
function askedByHook(source: string): string[] {
  return [...source.matchAll(HOOK)].map(([, namespace = ""]) => namespace.split(".")[0] ?? "");
}

const asked = sourceFiles(SRC_ROOT, new Set([".ts", ".tsx"])).flatMap((file) =>
  /useSurfaceTranslations\.ts$/.test(file)
    ? []
    : askedByHook(readFileSync(file, "utf8")).map((namespace) => ({
        file: relativeToPwa(file),
        namespace,
      })),
);

describe("the messages the browser receives", () => {
  it.each(SUPPORTED_LOCALES)("hold every namespace a hook asks for, in %s", (locale) => {
    const handed = new Set<string>(Object.keys(browserMessages(locale)));

    expect(asked.length).toBeGreaterThan(100);
    expect(asked.filter(({ namespace }) => !handed.has(namespace))).toEqual([]);
  });

  it.each(SUPPORTED_LOCALES)("leave out the long texts alone, in %s", (locale) => {
    const handed = browserMessages(locale);
    const withheld = Object.keys(CATALOGUES[locale]).filter((namespace) => !(namespace in handed));

    expect(withheld).toEqual(["about", "flow", "roadmap"]);
  });

  it("are checked against every way a hook names its namespace", () => {
    expect(askedByHook(`const t = useTranslations("roadmap");`)).toEqual(["roadmap"]);
    expect(askedByHook(`const t = useTranslations("roadmap.modules");`)).toEqual(["roadmap"]);
    expect(askedByHook("const t = useTranslations(\n  `about`,\n);")).toEqual(["about"]);
    expect(askedByHook(`const t = useSurfaceTranslations("flow");`)).toEqual(["flow"]);
    expect(askedByHook(`const t = useTranslations();`)).toEqual([""]);
    expect(askedByHook(`const t = await getTranslations("roadmap");`)).toEqual([]);
  });
});
