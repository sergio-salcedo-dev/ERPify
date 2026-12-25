import { readFileSync } from "node:fs";
import path from "node:path";
import { describe, expect, it } from "vitest";
import { relativeToPwa, sourceFiles, SRC_ROOT } from "./_catalogues";
import { declaresAtRoot, undeclaredLiterals } from "./_englishParts";
import { renderedLiterals } from "./_renderedLiterals";
import { SHOWN_DATA, withoutData } from "./_shownData";

/**
 * Copy written into a component is copy no catalogue holds, so it is rendered in one language whatever
 * the document declares. Copy a person reads is a catalogue key, so any literal in rendered position is
 * refused, by file and by text.
 *
 * Two things are exempt, and each exemption is checked:
 *
 * - a **dev-only surface** ({@link isDevOnly}), which nobody using the product reads and which stays English:
 *   the folder of a page that answers 404 when the dev tools are not available, and the components of
 *   {@link DEV_ONLY_COMPONENTS}, each mounted only by such a page or behind the same check. Every page of such
 *   a folder has to hide itself, nothing outside may import from it, and each surface has to declare its
 *   English;
 * - a **datum** ({@link SHOWN_DATA}): text shown exactly as the machine writes it, which no language translates,
 *   listed by file and by text. An entry covers every place where that file shows that text, a later one
 *   included, and one whose text its file no longer shows is refused.
 *
 * **What is read** ({@link renderedLiterals}), from the TypeScript AST of every `.tsx` under `src/`:
 *
 * - a JSX text node holding at least one letter, a character reference (`&nbsp;`) not being one;
 * - a literal in a JSX expression that renders — an element's `{…}` child — reached through the operators
 *   that only choose between values (`a ? "x" : "y"`, `a && "x"`, `a ?? "x"`), what only types or groups
 *   (`as`, `satisfies`, `!`, parentheses), a template's static text and its `${…}`, a list, what the callback
 *   of a `.map()` or a `.flatMap()` returns, or the name of a `const` of the same file, whatever that holds;
 * - the same, as what a component returns: a function whose name starts with a capital;
 * - the same, as the value of an attribute that carries copy ({@link isCopyAttribute}): the accessible
 *   name and description attributes, `title`, `placeholder`, `alt`, `label`, `description`, `children`, and
 *   any prop whose name ends in `Label`, `Title`, `Description`, `Message`, `Text`, `Heading`, `Placeholder` or
 *   `Hint`. The suffix is a rule rather than a list of the props that exist today, so a component growing
 *   a `confirmLabel` is covered by its name.
 *
 * **What it cannot see**, each of which still reaches the screen:
 *
 * - copy held in an object (a column definition, a map of labels), in a list whose items are read from a
 *   variable (`LIST.map((x) => x)`), in a constant another file exports or in a `let`, and everything in a
 *   `.ts` file;
 * - copy passed to a function (a toast, a thrown message, a schema's validation message) or returned by one
 *   that is not a component, a component built by a call (`memo(() => "x")`) included;
 * - a `metadata.title`, which the route-title gate holds to the catalogues instead;
 * - a prop whose name carries none of the suffixes above;
 * - a string built by concatenation, or children passed to `createElement`.
 *
 * So a green does not mean "nothing left to translate": it means no literal sits in rendered position.
 * That a surface speaks its reader's language is a claim about the surface, checked by reading it in the
 * other one.
 */
const TSX = new Set([".tsx"]);
/** The walk must be reading the application, not a narrowed corner of it. */
const FILE_FLOOR = 200;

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
  return withoutData(
    file,
    renderedLiterals(file, source).map(({ text }) => text),
  );
}

/** Every literal in rendered position a production file writes, named so that a failure says where to look. */
function hardcodedCopy(entries: readonly SourceEntry[]): string[] {
  return entries
    .filter(({ file }) => !isDevOnly(file))
    .flatMap((entry) => copyIn(entry).map((text) => `${entry.file}: ${text}`));
}

/** The exempted data its file no longer shows. */
function staleData(
  exempted: Readonly<Record<string, readonly string[]>>,
  shownIn: (file: string) => string | undefined,
): string[] {
  return Object.entries(exempted).flatMap(([file, data]) => {
    const shown = renderedLiterals(file, shownIn(file) ?? "").map(({ text }) => text);
    return data.filter((text) => !shown.includes(text)).map((text) => `${file}: ${text}`);
  });
}

describe("copy written into components", () => {
  it("is looked for in a universe that is really there", () => {
    expect(files.length).toBeGreaterThan(FILE_FLOOR);
    expect(files.some(({ file }) => file.startsWith("src/app/"))).toBe(true);
    expect(files.some(({ file }) => file.startsWith("src/components/"))).toBe(true);
    expect(files.some(({ file }) => file.startsWith("src/context/"))).toBe(true);
  });

  it("is refused: move it to messages/<locale>/<namespace>.json and render the key", () => {
    expect(hardcodedCopy(files)).toEqual([]);
  });

  it("is refused by file and text, whatever the other files hold", () => {
    const planted = (file: string, jsx: string) => ({ file, source: `const A = () => ${jsx};` });
    const [devOnlyPage] = devOnlyPages;

    expect(
      hardcodedCopy([
        planted("src/app/bank/page.tsx", `<p title="Close">Forgot password?</p>`),
        planted("src/components/Total.tsx", `<p>{t("total")}</p>`),
        planted("src/components/erpify/Logo.tsx", `<b>Erpify</b>`),
        planted("src/components/erpify/Wordmark.tsx", `<b>Erpify</b>`),
        planted(devOnlyPage.file, `<p>Planted</p>`),
      ]),
    ).toEqual([
      "src/app/bank/page.tsx: Close",
      "src/app/bank/page.tsx: Forgot password?",
      "src/components/erpify/Wordmark.tsx: Erpify",
    ]);
  });

  it("exempts only data that is still shown", () => {
    expect(staleData(SHOWN_DATA, sourceOf)).toEqual([]);
  });

  it("refuses an exemption whose text or whose file is gone", () => {
    const source = (file: string) =>
      file === "src/a.tsx" ? `const A = () => <b>Kept</b>;` : undefined;

    expect(
      staleData({ "src/a.tsx": ["Kept", "Dropped"], "src/gone.tsx": ["Kept"] }, source),
    ).toEqual(["src/a.tsx: Dropped", "src/gone.tsx: Kept"]);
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

describe("a literal in rendered position", () => {
  const texts = (jsx: string): string[] =>
    renderedLiterals("planted.tsx", `export const Planted = () => ${jsx};`).map(({ text }) => text);

  it("is text, a chosen literal, a template and a copy attribute", () => {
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

  it("is found when it is added to a component", () => {
    const before = `<form><button>{t("login.submit")}</button></form>`;
    const after = `<form><button>{t("login.submit")}</button><p>Forgot password?</p></form>`;

    expect(texts(after).length - texts(before).length).toBe(1);
  });

  it("is not what no language translates", () => {
    expect(texts(`<p className="text-sm" data-testid="login-form__error" id="x" />`)).toEqual([]);
    expect(texts(`<p>{t("login.title")}</p>`)).toEqual([]);
    expect(texts(`<p>{count} / {total} — 100%</p>`)).toEqual([]);
    expect(texts(`<p>{a}&nbsp;&middot;&#160;&#xA0;{b}</p>`)).toEqual([]);
    expect(texts(`<p>Don&apos;t &amp; won&apos;t</p>`)).toHaveLength(1);
    expect(texts(`<Input type="email" autoComplete="email" variant={"ghost"} />`)).toEqual([]);
  });

  it("is also a string constant of the same file where its name is rendered", () => {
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

  it("is seen under what only types, groups or quotes it", () => {
    expect(texts(`<p>{"Save" as string}</p>`)).toEqual(["Save"]);
    expect(texts(`<p>{"Save" satisfies string}</p>`)).toEqual(["Save"]);
    expect(texts(`<p>{(busy ? "Save" : undefined)!}</p>`)).toEqual(["Save"]);
    expect(texts(`<p>{(("Save"))}</p>`)).toEqual(["Save"]);
    expect(texts(`<input title={("Save" as const)!} />`)).toEqual(["Save"]);
  });

  it("is seen inside a template, beside its static text", () => {
    expect(texts('<p>{`${busy ? "Saving" : "Save"}`}</p>')).toEqual(["Saving", "Save"]);
    expect(texts('<p>{`Total: ${none ? "nothing" : n}`}</p>')).toEqual(["Total:", "nothing"]);
    expect(texts("<p>{`${a} / ${b}`}</p>")).toEqual([]);
  });

  it("is seen in a list, in what a list is mapped to and as a `children` attribute", () => {
    expect(texts(`<p>{["Save", busy && "Wait"]}</p>`)).toEqual(["Save", "Wait"]);
    expect(texts(`<p>{rows.map(() => "Save")}</p>`)).toEqual(["Save"]);
    expect(
      texts(`<p>{rows?.flatMap((row) => { return row.on ? "On" : <b>Off</b>; })}</p>`),
    ).toEqual(["On", "Off"]);
    expect(texts(`<p>{rows.filter(() => "Save")}</p>`)).toEqual([]);
    expect(texts(`<Button children="Save" />`)).toEqual(["Save"]);
  });

  it("is what a component returns, and not what another function does", () => {
    const of = (source: string) => renderedLiterals("planted.tsx", source).map(({ text }) => text);

    expect(of(`function Status() { return busy ? "Busy" : null; }`)).toEqual(["Busy"]);
    expect(of(`export default function Status() { return "Busy"; }`)).toEqual(["Busy"]);
    expect(of(`const Status = () => "Busy";`)).toEqual(["Busy"]);
    expect(of(`const Status = function () { return "Busy"; };`)).toEqual(["Busy"]);
    expect(of(`function Status() { const id = () => "x"; return <p id={id()} />; }`)).toEqual([]);
    expect(of(`function statusId() { return "busy"; }`)).toEqual([]);
  });

  it("is seen through a constant, whatever its initializer and however long the chain", () => {
    const shown = (declarations: string, jsx = `<p>{LABEL}</p>`) =>
      renderedLiterals("planted.tsx", `${declarations}\nconst Planted = () => ${jsx};`).map(
        ({ text }) => text,
      );

    expect(shown(`const LABEL = busy ? "Saving" : "Save";`)).toEqual(["Saving", "Save"]);
    expect(shown(`const LABEL = ("Save" as const)!;`)).toEqual(["Save"]);
    expect(shown(`const LABEL = ["Save", "Send"];`)).toEqual(["Save", "Send"]);
    expect(shown(`const WORD = "Save"; const LABEL = WORD;`)).toEqual(["Save"]);
    expect(shown("const WORD = 'Save'; const LABEL = `${WORD}`;")).toEqual(["Save"]);
    expect(shown(`const LABEL = OTHER; const OTHER = LABEL;`)).toEqual([]);
    expect(shown(`const LABEL = on ? "On" : OTHER; const OTHER = LABEL;`)).toEqual(["On"]);
  });

  it("is seen through a constant of the component, and the nearest declaration wins", () => {
    const of = (source: string) => renderedLiterals("planted.tsx", source).map(({ text }) => text);

    expect(of(`function A() { const label = b ? "Yes" : "No"; return <p>{label}</p>; }`)).toEqual([
      "Yes",
      "No",
    ]);
    expect(
      of(`const label = "Out"; function A() { const label = t("in"); return <p>{label}</p>; }`),
    ).toEqual([]);
    expect(of(`const label = "Out"; function A({ label }) { return <p>{label}</p>; }`)).toEqual([]);
    expect(
      of(
        `function A() { const label = "Out"; return id; } function B() { return <p>{label}</p>; }`,
      ),
    ).toEqual([]);
  });

  it("is not seen when another file names it or it goes through a call, as the header says", () => {
    expect(texts(`<p>{TITLE}</p>`)).toEqual([]);
    expect(texts(`<p>{{ on: "On" }[state]}</p>`)).toEqual([]);
    expect(texts(`<p>{"Total: " + total}</p>`)).toEqual([]);
    expect(texts(`<Button submitCopy="Save" />`)).toEqual([]);
    expect(texts(`<p>{label("Save")}</p>`)).toEqual([]);
  });
});
