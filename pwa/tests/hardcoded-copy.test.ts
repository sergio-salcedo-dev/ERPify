import { readFileSync } from "node:fs";
import ts from "typescript";
import { describe, expect, it } from "vitest";
import { relativeToPwa, sourceFiles, SRC_ROOT } from "./_catalogues";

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
 * re-measured. It counts dev-only surfaces too (the error gallery, the throwing fixture), which stay English
 * and leave this universe once the production surfaces are done.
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
 * - a route's `metadata.title`;
 * - a prop whose name carries none of the suffixes above;
 * - a string built by concatenation.
 *
 * So zero here will not mean "nothing left to translate": it means no literal sits in rendered position.
 * A surface is migrated when its copy comes from a catalogue, which is a claim about the surface, checked
 * by reading it in the other language.
 */
const CEILING = 1212;

const TSX = new Set([".tsx"]);
/** The walk must be reading the application, not a narrowed corner of it. */
const FILE_FLOOR = 200;

const COPY_ATTRIBUTES = new Set([
  "aria-label",
  "aria-description",
  "aria-placeholder",
  "aria-roledescription",
  "aria-valuetext",
  "title",
  "placeholder",
  "alt",
  "label",
  "description",
]);
const COPY_SUFFIX = /(?:Label|Title|Description|Message|Text|Heading|Placeholder|Hint)$/;
const LETTER = /\p{L}/u;
/** A character reference spells a symbol with letters: `&nbsp;` and `&middot;` are not copy. */
const ENTITY = /&[#\w]+;/g;
const CHOOSING_OPERATORS = new Set([
  ts.SyntaxKind.AmpersandAmpersandToken,
  ts.SyntaxKind.BarBarToken,
  ts.SyntaxKind.QuestionQuestionToken,
]);

export function isCopyAttribute(name: string): boolean {
  return COPY_ATTRIBUTES.has(name) || COPY_SUFFIX.test(name);
}

export interface RenderedLiteral {
  line: number;
  text: string;
}

/** The literals an expression can evaluate to, through the operators that only choose between values. */
function literalsOf(expression: ts.Expression | undefined): ts.Node[] {
  if (expression === undefined) return [];
  if (ts.isStringLiteral(expression) || ts.isNoSubstitutionTemplateLiteral(expression)) {
    return [expression];
  }
  if (ts.isTemplateExpression(expression)) return [expression];
  if (ts.isParenthesizedExpression(expression)) return literalsOf(expression.expression);
  if (ts.isConditionalExpression(expression)) {
    return [...literalsOf(expression.whenTrue), ...literalsOf(expression.whenFalse)];
  }
  if (ts.isBinaryExpression(expression) && CHOOSING_OPERATORS.has(expression.operatorToken.kind)) {
    return [...literalsOf(expression.left), ...literalsOf(expression.right)];
  }
  return [];
}

function textOf(node: ts.Node): string {
  if (ts.isTemplateExpression(node)) {
    return [node.head.text, ...node.templateSpans.map((span) => span.literal.text)].join(" ");
  }
  return ts.isStringLiteral(node) || ts.isNoSubstitutionTemplateLiteral(node) || ts.isJsxText(node)
    ? node.text
    : "";
}

export function renderedLiterals(file: string, source: string): RenderedLiteral[] {
  const tree = ts.createSourceFile(file, source, ts.ScriptTarget.Latest, true, ts.ScriptKind.TSX);
  const found: RenderedLiteral[] = [];
  const count = (nodes: readonly ts.Node[]): void => {
    for (const node of nodes) {
      const text = textOf(node).trim();
      if (LETTER.test(text.replace(ENTITY, ""))) {
        const { line } = tree.getLineAndCharacterOfPosition(node.getStart());
        found.push({ line: line + 1, text });
      }
    }
  };

  const visit = (node: ts.Node): void => {
    if (ts.isJsxText(node)) {
      count([node]);
    } else if (ts.isJsxExpression(node) && !ts.isJsxAttribute(node.parent)) {
      count(literalsOf(node.expression));
    } else if (ts.isJsxAttribute(node) && isCopyAttribute(node.name.getText(tree))) {
      const value = node.initializer;
      if (value !== undefined && ts.isStringLiteral(value)) count([value]);
      else if (value !== undefined && ts.isJsxExpression(value))
        count(literalsOf(value.expression));
    }
    ts.forEachChild(node, visit);
  };
  visit(tree);

  return found;
}

const files = sourceFiles(SRC_ROOT, TSX);
const perFile = files
  .map((file) => ({
    file: relativeToPwa(file),
    count: renderedLiterals(file, readFileSync(file, "utf8")).length,
  }))
  .filter(({ count }) => count > 0);
const total = perFile.reduce((sum, { count }) => sum + count, 0);

describe("copy still written into components", () => {
  it("is counted over a universe that is really there", () => {
    expect(files.length).toBeGreaterThan(FILE_FLOOR);
    expect(files.some((file) => relativeToPwa(file).startsWith("src/app/"))).toBe(true);
    expect(files.some((file) => relativeToPwa(file).startsWith("src/components/"))).toBe(true);
    expect(files.some((file) => relativeToPwa(file).startsWith("src/context/"))).toBe(true);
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
