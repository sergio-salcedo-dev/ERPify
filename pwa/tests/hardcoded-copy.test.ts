import { readFileSync } from "node:fs";
import path from "node:path";
import { describe, expect, it } from "vitest";
import { relativeToPwa, sourceFiles, SRC_ROOT } from "./_catalogues";
import { declaresAtRoot, undeclaredLiterals } from "./_englishParts";
import { renderedLiterals } from "./_renderedLiterals";

/**
 * Copy written into a component is copy no catalogue holds, so it is rendered in one language whatever
 * the document declares. This gate counts what is left of it and holds the count to {@link CEILING}.
 *
 * **It is a ratchet, and the comparison is equality.** Adding a literal reds it, and so does removing
 * one without lowering the constant — a ceiling left above the count is room for the next literal to
 * arrive unseen. A surface that moves to catalogues lowers the number by what it moved, in the same
 * change. The number never goes up: copy a person reads is a catalogue key.
 *
 * It is one net number. A change that adds a literal and removes another stays green, and two pull requests
 * that each lower it to the same value merge without a conflict and red `main`, where the constant is then
 * re-measured.
 *
 * What is left is the long-form pages ({@link LONG_FORM}), and the count says so: a literal anywhere else is
 * refused by name. Two things are outside it:
 *
 * - a **dev-only surface** ({@link isDevOnly}), which nobody using the product reads and which stays English:
 *   the folder of a page that answers 404 when the dev tools are not available, and the components of
 *   {@link DEV_ONLY_COMPONENTS}, each mounted only by such a page or behind the same check. Every page of such
 *   a folder has to hide itself, nothing outside may import from it, and each surface has to declare its
 *   English;
 * - a **datum** ({@link DATA}): text shown exactly as the machine writes it, which no language translates.
 *
 * **What is counted** ({@link renderedLiterals}), read from the TypeScript AST of every `.tsx` under
 * `src/`:
 *
 * - a JSX text node holding at least one letter, a character reference (`&nbsp;`) not being one;
 * - a literal in a JSX expression that renders — an element's `{…}` child — reached through the operators
 *   that only choose between values (`a ? "x" : "y"`, `a && "x"`, `a ?? "x"`, parentheses) and through a
 *   template's static text, or through the name of a string constant of the same file;
 * - the same, as the value of an attribute that carries copy ({@link isCopyAttribute}): the accessible
 *   name and description attributes, `title`, `placeholder`, `alt`, `label`, `description`, and any prop
 *   whose name ends in `Label`, `Title`, `Description`, `Message`, `Text`, `Heading`, `Placeholder` or
 *   `Hint`. The suffix is a rule rather than a list of the props that exist today, so a component growing
 *   a `confirmLabel` is covered by its name.
 *
 * **What it cannot see**, each of which still reaches the screen:
 *
 * - copy held in an object or an array (a column definition, a `_lib` data file), in a constant another file
 *   exports, or in a local variable, and everything in a `.ts` file;
 * - copy passed to a function — a toast, a thrown message, a schema's validation message;
 * - a `metadata.title`, which the route-title gate holds to the catalogues instead;
 * - a prop whose name carries none of the suffixes above;
 * - a string built by concatenation.
 *
 * So zero here will not mean "nothing left to translate": it means no literal sits in rendered position.
 * A surface is migrated when its copy comes from a catalogue, which is a claim about the surface, checked
 * by reading it in the other language.
 */
const CEILING = 58;

const TSX = new Set([".tsx"]);
/** The walk must be reading the application, not a narrowed corner of it. */
const FILE_FLOOR = 200;

/** Pages of prose, still written in English and declaring it. */
const LONG_FORM = [
  "src/app/backoffice/about/",
  "src/app/backoffice/docs/flow/",
  "src/app/backoffice/roadmap/",
];

/** Literals that are the datum itself, by the file showing them. Exactly these, so none outlives its use. */
const DATA: Readonly<Record<string, readonly string[]>> = {
  // The member names of the API's `debug` block, which only a development build receives.
  "src/components/erpify/ProblemDisplay.tsx": ["exception", "message", "file", "chain"],
  // The product's name.
  "src/components/erpify/Logo.tsx": ["Erpify"],
  // The sentinel the API writes over an erased value.
  "src/context/backoffice/audit/infrastructure/ui/RedactedValue.tsx": ["[REDACTED]"],
};

/** Dev-only components that live outside a dev-only page's folder. */
const DEV_ONLY_COMPONENTS: Readonly<Record<string, string>> = {
  DevSessionSwitcher: "src/context/shared/access/infrastructure/ui/DevSessionSwitcher.tsx",
  DevToolsMenu: "src/context/shared/dev-tools/infrastructure/ui/DevToolsMenu.tsx",
};

const files = sourceFiles(SRC_ROOT, TSX).map((file) => ({
  file: relativeToPwa(file),
  source: readFileSync(file, "utf8"),
}));
const sourceOf = (file: string): string | undefined =>
  files.find((candidate) => candidate.file === file)?.source;

interface SourceEntry {
  file: string;
  source: string;
}

const IMPORTED = /(?:\bfrom|\bimport)\s*\(?\s*["'`]([@.][^"'`]*)["'`]/g;
const HIDES_ITSELF = /if \(!isDevToolsAvailable\(\)\) \{\s*notFound\(\);/;
const devOnlyPages = files.filter(
  ({ file, source }) => path.basename(file) === "page.tsx" && HIDES_ITSELF.test(source),
);
const devOnlyFolders = devOnlyPages.map(({ file }) => `${path.dirname(file)}/`);

/** The files outside every one of `folders` that import from inside one, by alias or by relative path. */
function importersInto(folders: readonly string[], entries: readonly SourceEntry[]): string[] {
  const inside = (file: string): boolean => folders.some((folder) => file.startsWith(folder));
  return entries
    .filter(
      ({ file, source }) =>
        !inside(file) &&
        [...source.matchAll(IMPORTED)].some(([, specifier]) =>
          inside(
            specifier.startsWith("@/")
              ? specifier.replace("@/", "src/")
              : path.posix.join(path.dirname(file), specifier),
          ),
        ),
    )
    .map(({ file }) => file);
}

/** The pages inside a dev-only folder that do not hide themselves. */
function unguardedPages(folders: readonly string[], entries: readonly SourceEntry[]): string[] {
  return entries
    .filter(
      ({ file, source }) =>
        path.basename(file) === "page.tsx" &&
        folders.some((folder) => file.startsWith(folder)) &&
        !HIDES_ITSELF.test(source),
    )
    .map(({ file }) => file);
}

/** Whether a file mounts a component anywhere but on the true side of the dev-tools check. */
function mountsUnguarded(name: string, source: string): boolean {
  const mounts = source.match(new RegExp(`<${name}\\b`, "g")) ?? [];
  const guarded =
    source.match(
      new RegExp(`(?<!!\\s*)\\bisDevToolsAvailable\\(\\) \\? \\(?\\s*<${name}\\b`, "g"),
    ) ?? [];
  return mounts.length !== guarded.length;
}

function isDevOnly(file: string): boolean {
  return (
    Object.values(DEV_ONLY_COMPONENTS).includes(file) ||
    devOnlyFolders.some((folder) => file.startsWith(folder))
  );
}

function copyIn({ file, source }: SourceEntry): string[] {
  const data = DATA[file] ?? [];
  return renderedLiterals(file, source)
    .map(({ text }) => text)
    .filter((text) => !data.includes(text));
}

const perFile = files
  .filter(({ file }) => !isDevOnly(file))
  .map((entry) => ({ file: entry.file, count: copyIn(entry).length }))
  .filter(({ count }) => count > 0);
const total = perFile.reduce((sum, { count }) => sum + count, 0);

describe("copy still written into components", () => {
  it("is counted over a universe that is really there", () => {
    expect(files.length).toBeGreaterThan(FILE_FLOOR);
    expect(files.some(({ file }) => file.startsWith("src/app/"))).toBe(true);
    expect(files.some(({ file }) => file.startsWith("src/components/"))).toBe(true);
    expect(files.some(({ file }) => file.startsWith("src/context/"))).toBe(true);
  });

  it("is exactly the ceiling: a new literal is refused, a removed one lowers the constant", () => {
    const heaviest = [...perFile]
      .sort((a, b) => b.count - a.count)
      .slice(0, 15)
      .map(({ file, count }) => `${count} ${file}`);
    const verdict =
      total > CEILING
        ? "Rendered copy was added as a literal. Move it to messages/<locale>/<namespace>.json and render the key."
        : "Literals were removed. Lower CEILING to the count in the same change.";

    expect({ total, verdict: total === CEILING ? "" : verdict, heaviest }).toEqual({
      total: CEILING,
      verdict: "",
      heaviest,
    });
  });

  it("is left in the long-form pages alone", () => {
    const elsewhere = perFile.filter(
      ({ file }) => !LONG_FORM.some((folder) => file.startsWith(folder)),
    );
    expect(elsewhere).toEqual([]);

    const finished = LONG_FORM.filter(
      (folder) => !perFile.some(({ file }) => file.startsWith(folder)),
    );
    expect(finished).toEqual([]);
  });

  it("exempts only data that is still shown", () => {
    for (const [file, data] of Object.entries(DATA)) {
      const shown = renderedLiterals(file, sourceOf(file) ?? "").map(({ text }) => text);
      expect(
        data.filter((text) => !shown.includes(text)),
        file,
      ).toEqual([]);
    }
  });
});

describe("a dev-only surface", () => {
  it("is found by the check that hides it", () => {
    expect(devOnlyPages.map(({ file }) => file)).toEqual(
      expect.arrayContaining([
        "src/app/(errors)/dev-throw/page.tsx",
        "src/app/backoffice/dev-tools/page.tsx",
        "src/app/backoffice/dev-tools/error-gallery/page.tsx",
        "src/app/backoffice/dev-tools/image-upload/page.tsx",
      ]),
    );
  });

  it("declares its English on its root, or on a layout above it", () => {
    const writing = devOnlyPages.filter((page) =>
      files.some(
        (entry) => entry.file.startsWith(`${path.dirname(page.file)}/`) && copyIn(entry).length > 0,
      ),
    );
    const silent = writing.filter(({ file, source }) => {
      if (declaresAtRoot(source)) return false;
      for (let folder = path.dirname(file); folder !== "src"; folder = path.dirname(folder)) {
        const layout = sourceOf(`${folder}/layout.tsx`);
        if (layout !== undefined && declaresAtRoot(layout)) return false;
      }
      return true;
    });

    expect(writing.length).toBeGreaterThan(1);
    expect(silent.map(({ file }) => file)).toEqual([]);
  });

  it.each(Object.entries(DEV_ONLY_COMPONENTS))(
    "%s is mounted only where production does not reach, and its English is declared there or by itself",
    (name, file) => {
      const source = sourceOf(file) ?? "";
      expect(renderedLiterals(file, source).length).toBeGreaterThan(0);

      const mounts = files.filter((entry) => new RegExp(`<${name}\\b`).test(entry.source));
      const outside = mounts.filter((entry) => !isDevOnly(entry.file));
      const exposed = outside.filter((entry) => mountsUnguarded(name, entry.source));

      expect(mounts.length).toBeGreaterThan(0);
      expect(exposed.map((entry) => entry.file)).toEqual([]);
      expect(outside.length > 0 ? undeclaredLiterals(source) : []).toEqual([]);
    },
  );
});

describe("a dev-only folder", () => {
  const FOLDER = ["src/app/tools/"];
  const page = (body: string) => ({ file: "src/app/tools/inner/page.tsx", source: body });
  const GUARD = "if (!isDevToolsAvailable()) {\n    notFound();\n  }";

  it("is imported by nothing outside it", () => {
    const from = (specifier: string) =>
      importersInto(FOLDER, [{ file: "src/app/bank/page.tsx", source: specifier }]);

    expect(importersInto(devOnlyFolders, files)).toEqual([]);
    expect(from(`import { X } from "@/app/tools/_components/X";`)).toHaveLength(1);
    expect(from(`import { X } from "../tools/_components/X";`)).toHaveLength(1);
    expect(from(`export { X } from "../tools/_components/X";`)).toHaveLength(1);
    expect(from(`const X = dynamic(() => import("../tools/_components/X"));`)).toHaveLength(1);
    expect(from(`import { X } from "@/app/toolsmith/X";`)).toEqual([]);
  });

  it("holds no page that does not hide itself", () => {
    expect(unguardedPages(devOnlyFolders, files)).toEqual([]);
    expect(unguardedPages(FOLDER, [page(GUARD)])).toEqual([]);
    expect(unguardedPages(FOLDER, [page("return <p />;")])).toHaveLength(1);
    expect(unguardedPages(FOLDER, [page(GUARD.replace("!", ""))])).toHaveLength(1);
  });

  it("lends its components only to the true side of the check", () => {
    expect(mountsUnguarded("Tool", "{isDevToolsAvailable() ? <Tool /> : null}")).toBe(false);
    expect(mountsUnguarded("Tool", "{!isDevToolsAvailable() ? <Tool /> : null}")).toBe(true);
    expect(mountsUnguarded("Tool", "{isDevToolsAvailable() ? null : <Tool />}")).toBe(true);
    expect(mountsUnguarded("Tool", "<Tool />")).toBe(true);
  });
});

describe("the count", () => {
  const texts = (jsx: string): string[] =>
    renderedLiterals("planted.tsx", `export const Planted = () => ${jsx};`).map(({ text }) => text);

  it("sees text, a chosen literal, a template and a copy attribute", () => {
    expect(texts(`<p>Sign in</p>`)).toEqual(["Sign in"]);
    expect(texts(`<p>{busy ? "Saving" : "Save"}</p>`)).toEqual(["Saving", "Save"]);
    expect(texts(`<p>{error && ("Failed" ?? "x")}</p>`)).toEqual(["Failed", "x"]);
    expect(texts("<p>{`Page ${page} of ${pages}`}</p>")).toEqual(["Page   of"]);
    expect(texts(`<input aria-label="Search" placeholder={"Type a name"} />`)).toEqual([
      "Search",
      "Type a name",
    ]);
    expect(
      texts(`<Dialog confirmLabel="Delete" emptyMessage={none ? "Nothing" : undefined} />`),
    ).toEqual(["Delete", "Nothing"]);
  });

  it("counts one literal added to a component", () => {
    const before = `<form><button>{t("login.submit")}</button></form>`;
    const after = `<form><button>{t("login.submit")}</button><p>Forgot password?</p></form>`;

    expect(texts(after).length - texts(before).length).toBe(1);
  });

  it("does not count what is not copy", () => {
    expect(texts(`<p className="text-sm" data-testid="login-form__error" id="x" />`)).toEqual([]);
    expect(texts(`<p>{t("login.title")}</p>`)).toEqual([]);
    expect(texts(`<p>{count} / {total} — 100%</p>`)).toEqual([]);
    expect(texts(`<p>{a}&nbsp;&middot;&#160;&#xA0;{b}</p>`)).toEqual([]);
    expect(texts(`<p>Don&apos;t &amp; won&apos;t</p>`)).toHaveLength(1);
    expect(texts(`<Input type="email" autoComplete="email" variant={"ghost"} />`)).toEqual([]);
  });

  it("sees a string constant of the same file where its name is rendered", () => {
    const sent = (declaration: string, jsx: string) =>
      renderedLiterals("planted.tsx", `${declaration}\nconst Planted = () => ${jsx};`).map(
        ({ text }) => text,
      );

    expect(sent(`const LABEL = "Sending…";`, `<span>{LABEL}</span>`)).toEqual(["Sending…"]);
    expect(sent(`export const LABEL = "Send" as const;`, `<b>{busy ? LABEL : null}</b>`)).toEqual([
      "Send",
    ]);
    expect(sent(`const LABEL = "Search";`, `<input aria-label={LABEL} />`)).toEqual(["Search"]);
    expect(sent(`const ID = "form__error";`, `<p id={ID} data-testid={ID} />`)).toEqual([]);
  });

  it("is blind to copy another file names, or that goes through a call, as its header says", () => {
    expect(texts(`<p>{TITLE}</p>`)).toEqual([]);
    expect(texts(`<Button submitCopy="Save" />`)).toEqual([]);
    expect(texts(`<p>{label("Save")}</p>`)).toEqual([]);
  });
});
