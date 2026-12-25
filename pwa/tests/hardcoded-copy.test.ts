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
 *   {@link DEV_ONLY_COMPONENTS}, each mounted only by such a page or behind the same check. In exchange each
 *   has to declare its English;
 * - a **datum** ({@link DATA}): text shown exactly as the machine writes it, which no language translates.
 *
 * **What is counted** ({@link renderedLiterals}), read from the TypeScript AST of every `.tsx` under
 * `src/`:
 *
 * - a JSX text node holding at least one letter, a character reference (`&nbsp;`) not being one;
 * - a literal in a JSX expression that renders — an element's `{…}` child — reached through the operators
 *   that only choose between values (`a ? "x" : "y"`, `a && "x"`, `a ?? "x"`, parentheses) and through a
 *   template's static text;
 * - the same, as the value of an attribute that carries copy ({@link isCopyAttribute}): the accessible
 *   name and description attributes, `title`, `placeholder`, `alt`, `label`, `description`, and any prop
 *   whose name ends in `Label`, `Title`, `Description`, `Message`, `Text`, `Heading`, `Placeholder` or
 *   `Hint`. The suffix is a rule rather than a list of the props that exist today, so a component growing
 *   a `confirmLabel` is covered by its name.
 *
 * **What it cannot see**, each of which still reaches the screen:
 *
 * - copy held in a constant, an object or an array and rendered through an identifier (`{TITLE}`, a
 *   column definition, a `_lib` data file), and everything in a `.ts` file;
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

const HIDES_ITSELF = /if \(!isDevToolsAvailable\(\)\) \{\s*notFound\(\);/;
const devOnlyPages = files.filter(
  ({ file, source }) => path.basename(file) === "page.tsx" && HIDES_ITSELF.test(source),
);
const devOnlyFolders = devOnlyPages.map(({ file }) => `${path.dirname(file)}/`);

function isDevOnly(file: string): boolean {
  return (
    Object.values(DEV_ONLY_COMPONENTS).includes(file) ||
    devOnlyFolders.some((folder) => file.startsWith(folder))
  );
}

function copyIn({ file, source }: { file: string; source: string }): string[] {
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

      const mounts = files.filter((entry) => entry.source.includes(`<${name}`));
      const outside = mounts.filter((entry) => !isDevOnly(entry.file));
      const exposed = outside.filter(
        (entry) =>
          entry.source.split(`<${name}`).length !==
          entry.source.split(`isDevToolsAvailable() ? <${name}`).length,
      );

      expect(mounts.length).toBeGreaterThan(0);
      expect(exposed.map((entry) => entry.file)).toEqual([]);
      expect(outside.length > 0 ? undeclaredLiterals(source) : []).toEqual([]);
    },
  );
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

  it("is blind to copy rendered through an identifier or a call, as its header says", () => {
    expect(texts(`<p>{TITLE}</p>`)).toEqual([]);
    expect(texts(`<Button submitCopy="Save" />`)).toEqual([]);
    expect(texts(`<p>{label("Save")}</p>`)).toEqual([]);
  });
});
