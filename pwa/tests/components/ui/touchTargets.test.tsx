import { readdirSync, readFileSync } from "node:fs";
import path from "node:path";
import ts from "typescript";
import { describe, expect, it, vi } from "vitest";
import { render, screen } from "@testing-library/react";
import { renderWithIntl } from "../../_intl";
import { buttonVariants } from "@/components/ui/button-variants";
import { CopyButton } from "@/components/erpify/CopyButton";
import { DataTable } from "@/components/erpify/DataTable";
import { Logo } from "@/components/erpify/Logo";
import { Input } from "@/components/ui/input";
import { BanksActiveFilters } from "@/app/backoffice/banks/_components/BanksActiveFilters";
import { BankAccountsActiveFilters } from "@/app/backoffice/bank-accounts/_components/BankAccountsActiveFilters";

// jsdom evaluates no media query: these pin the utilities, which compile to
// `@media (any-pointer: coarse)`. Desktop classes must stay untouched.

it.each([
  ["default", "h-8", "any-pointer-coarse:h-11"],
  ["xs", "h-6", "any-pointer-coarse:h-11"],
  ["sm", "h-7", "any-pointer-coarse:h-11"],
  ["lg", "h-9", "any-pointer-coarse:h-11"],
  ["icon", "size-8", "any-pointer-coarse:size-11"],
  ["icon-xs", "size-6", "any-pointer-coarse:size-11"],
  ["icon-sm", "size-7", "any-pointer-coarse:size-11"],
  ["icon-lg", "size-9", "any-pointer-coarse:size-11"],
] as const)(
  "Button size %s keeps %s and grows to 44px on coarse pointers",
  (size, base, coarse) => {
    const classes = buttonVariants({ size }).split(/\s+/);
    expect(classes).toContain(base);
    expect(classes).toContain(coarse);
  },
);

it.each(["app/backoffice/BackOfficeLayoutClient.tsx", "app/_components/Navbar.tsx"])(
  "the menu button of %s is 44px on coarse pointers",
  (file) => {
    const source = readFileSync(path.resolve(__dirname, "../../../src", file), "utf8");
    const button = source.split("\n").find((line) => /className="[^"]*\bp-2 text-/.test(line));
    expect(button).toContain("any-pointer-coarse:size-11");
  },
);

it("a copy button with no text is 44px wide as well as tall on coarse pointers", () => {
  renderWithIntl(<CopyButton value="x" iconOnly className="size-10" />);
  expect(screen.getByRole("button")).toHaveClass(
    "any-pointer-coarse:h-11",
    "any-pointer-coarse:min-w-11",
  );
});

it("the logo is 44px both ways on coarse pointers when it is a link", () => {
  renderWithIntl(<Logo href="/" iconOnly />);
  expect(screen.getByRole("link")).toHaveClass(
    "any-pointer-coarse:min-h-11",
    "any-pointer-coarse:min-w-11",
  );
});

it("Input keeps h-8 and grows to 44px on coarse pointers", () => {
  render(<Input aria-label="x" />);
  expect(screen.getByLabelText("x")).toHaveClass("h-8", "any-pointer-coarse:h-11");
});

it.each([
  [
    "banks",
    <BanksActiveFilters
      key="b"
      chips={[{ key: "name", value: "Acme" }]}
      onRemove={vi.fn()}
      onClearAll={vi.fn()}
    />,
    "banks-filters__chip-name",
  ],
  [
    "bank accounts",
    <BankAccountsActiveFilters
      key="a"
      chips={[{ key: "holderName", value: "Alice" }]}
      onRemove={vi.fn()}
      onClearAll={vi.fn()}
    />,
    "bank-accounts-filters__chip-holderName",
  ],
])("%s chip-remove is 24px (WCAG 2.5.8) and 44px on coarse pointers", (_n, ui, testId) => {
  renderWithIntl(ui);
  expect(screen.getByTestId(testId)).toHaveClass("size-6", "any-pointer-coarse:size-11");
  expect(screen.getByTestId(testId)).not.toHaveClass("size-4");
});

// The select-all area is 44 px on a coarse pointer, so a lower header lets it hang over the first row.
it.each(["compact", "comfortable"] as const)(
  "a %s table has a header and rows of 44px on coarse pointers",
  (density) => {
    render(
      <DataTable
        caption="Rows"
        columns={[{ id: "name", header: "Name", cell: (row: { id: string }) => row.id }]}
        data={[{ id: "a" }]}
        rowKey={(row) => row.id}
        density={density}
      />,
    );
    const [header, row] = screen.getAllByRole("row");
    expect(header).toHaveClass("any-pointer-coarse:h-11");
    expect([...row.classList].some((name) => /(?:^|:)h-11$/.test(name))).toBe(true);
  },
);

// A text link or a label has no height of its own, so its class shape is what finds it. These are the shapes
// that grow; a link inside a sentence, or one of another shape, is not looked at.
it.each([
  ["a back link or a sort header", "hover:text-foreground inline-flex items-center gap-1", 10],
  ["a role checkbox label", "hover:bg-accent flex items-center gap-2 rounded-md border p-2", 2],
  ["the toggle of a long change", "self-start text-xs font-medium underline-offset-2", 1],
  ["the sign-in link after a password change", "change-password-form__sign-in text-foreground", 1],
  ["an audit level segment", "rounded px-3 py-1 text-xs font-medium transition-colors", 1],
  ["a link under a sign-in or recovery form", 'className="text-brand', 4],
  ["a link on a line of its own", "text-sm underline underline-offset-2", 2],
  ["the link of a standing notice", "notice-banner__link", 1],
  ["the way out of an expired session", "text-primary text-sm font-medium underline", 1],
  ["the sign-in link after a second factor", "text-foreground text-sm font-medium underline", 1],
  ["a page the dashboard offers", "dashboard__quick-access-link text-foreground", 1],
  ["the id of an error, which copies itself", "correlation-id-chip__token group", 1],
  ["a text field that grows with its text", "min-h-8 w-full min-w-0 resize-none", 1],
  ["the link of a member of the organization", "text-foreground min-w-0 underline-offset-2", 1],
  ["a link from one record to another", "text-[var(--erpify-brand)]", 3],
  ["the link of a bank account on a card", "bank-accounts-cards__holder text-foreground", 1],
  ["the link of a bank account in a stacked row", "bank-accounts-stacked__link", 1],
  ["a section of the sidebar", "sidebar-item w-full", 1],
  ["a page under a section", "w-full flex items-center gap-2.5 p-2", 2],
] as const)("%s is 44px tall on coarse pointers", (_what, shape, atLeast) => {
  const root = path.resolve(__dirname, "../../../src");
  const lines = readdirSync(root, { recursive: true, encoding: "utf8" })
    .filter((file) => file.endsWith(".tsx"))
    .flatMap((file) => readFileSync(path.join(root, file), "utf8").split("\n"))
    .filter((line) => line.includes(shape));

  expect(lines.length).toBeGreaterThanOrEqual(atLeast);
  expect(lines.filter((line) => !line.includes("any-pointer-coarse:min-h-11"))).toEqual([]);
});

/**
 * Every control that is 36 px tall on desktop (`h-9`) grows to 44 px on a coarse pointer. The
 * universe is derived from the tree, never listed: every class string under `src/` is read from
 * the TypeScript AST, and one is a CONTROL class string when either signal holds —
 *
 * - it carries an interaction-state variant (`focus:`, `focus-visible:`, `hover:`, `active:`,
 *   `disabled:`), which only something a person operates needs; or
 * - it is the literal `className` of an intrinsic interactive element (`<button>`, `<select>`,
 *   `<input>`, `<textarea>`, `<a>`, `<summary>`), which catches a control spelled with no state.
 *
 * A row height (`{ compact: "h-9" }`) or a skeleton row is neither, and stays out by shape rather
 * than by an exemption line. A template literal is read whole (head and every span's literal
 * text), so a substitution between the height and the state variant does not split the string.
 *
 * The universe asserts itself: a file floor and a sentinel guard the walk (a narrowed root keeps
 * an empty violation list green), and a floor on the control strings found guards the classifier
 * (one that matches nothing is green over everything).
 *
 * A green proves nothing about classes assembled across arguments (`cn("h-9", state)` with the
 * state in a different literal and the element not intrinsic), a height arriving through a
 * variable, a 36 px control spelled other than `h-9`, or what the browser actually renders —
 * jsdom evaluates no media query, so a touch-profile measurement is not this test.
 */
describe("control-height h-9 pairs with the coarse-pointer height", () => {
  const PWA_ROOT = path.resolve(__dirname, "../../..");
  const SRC_ROOT = path.join(PWA_ROOT, "src");
  const SOURCE_EXTENSIONS = new Set([".ts", ".tsx", ".js", ".jsx"]);
  const CONTROL_HEIGHT = "h-9";
  const COARSE_HEIGHT = "any-pointer-coarse:h-11";
  const INTERACTIVE_ELEMENTS = new Set(["a", "button", "input", "select", "summary", "textarea"]);
  const INTERACTION_STATE = /^(?:[a-z-]+:)*(?:focus|focus-visible|hover|active|disabled):/;
  /** A file the walk must reach and the classifier must find a control in. */
  const SENTINEL = "src/app/backoffice/users/_components/UsersFilters.tsx";
  /** Far below today's ~530 files, far above any one subtree. */
  const MIN_WALKED_FILES = 300;
  /** Today 11 control strings carry `h-9`; a classifier finding fewer than this has gone blind. */
  const MIN_CONTROL_STRINGS = 9;

  interface ClassString {
    file: string;
    line: number;
    tokens: string[];
  }

  const toPosix = (file: string): string => file.split(path.sep).join("/");

  function isInteractiveClassName(node: ts.Node): boolean {
    const holder = ts.isJsxExpression(node.parent) ? node.parent.parent : node.parent;
    if (!ts.isJsxAttribute(holder) || holder.name.getText() !== "className") {
      return false;
    }
    const element = holder.parent.parent;
    return (
      (ts.isJsxOpeningElement(element) || ts.isJsxSelfClosingElement(element)) &&
      ts.isIdentifier(element.tagName) &&
      INTERACTIVE_ELEMENTS.has(element.tagName.text)
    );
  }

  function isControlClassString(node: ts.Node, tokens: string[]): boolean {
    return tokens.some((token) => INTERACTION_STATE.test(token)) || isInteractiveClassName(node);
  }

  /** Control class strings in one source carrying the control height. */
  function controlHeightStrings(code: string, file: string): ClassString[] {
    const source = ts.createSourceFile(file, code, ts.ScriptTarget.Latest, true, ts.ScriptKind.TSX);
    const found: ClassString[] = [];

    const consider = (node: ts.Node, text: string): void => {
      const tokens = text.split(/\s+/).filter(Boolean);
      if (tokens.includes(CONTROL_HEIGHT) && isControlClassString(node, tokens)) {
        const { line } = source.getLineAndCharacterOfPosition(node.getStart(source));
        found.push({ file, line: line + 1, tokens });
      }
    };

    const visit = (node: ts.Node): void => {
      if (ts.isStringLiteral(node) || ts.isNoSubstitutionTemplateLiteral(node)) {
        consider(node, node.text);
        return;
      }
      if (ts.isTemplateExpression(node)) {
        consider(
          node,
          [node.head.text, ...node.templateSpans.map((s) => s.literal.text)].join(" "),
        );
        node.templateSpans.forEach((span) => visit(span.expression));
        return;
      }
      ts.forEachChild(node, visit);
    };

    visit(source);
    return found;
  }

  const files = readdirSync(SRC_ROOT, { recursive: true, withFileTypes: true })
    .filter((entry) => entry.isFile() && SOURCE_EXTENSIONS.has(path.extname(entry.name)))
    .map((entry) => path.join(entry.parentPath, entry.name));
  const strings = files.flatMap((absolute) =>
    controlHeightStrings(
      readFileSync(absolute, "utf8"),
      toPosix(path.relative(PWA_ROOT, absolute)),
    ),
  );
  const bare = (found: ClassString[]): string[] =>
    found
      .filter(({ tokens }) => !tokens.includes(COARSE_HEIGHT))
      .map(({ file, line }) => `${file}:${line}`);

  it("walks the whole source tree", () => {
    expect(files.length).toBeGreaterThanOrEqual(MIN_WALKED_FILES);
    expect(files.map((file) => toPosix(path.relative(PWA_ROOT, file)))).toContain(SENTINEL);
  });

  it("finds the control-height class strings the tree holds", () => {
    expect(strings.length).toBeGreaterThanOrEqual(MIN_CONTROL_STRINGS);
    expect(strings.map(({ file }) => file)).toContain(SENTINEL);
  });

  it("pairs every control-height h-9 with any-pointer-coarse:h-11", () => {
    expect(bare(strings)).toEqual([]);
  });

  it.each([
    ["a bare intrinsic select", `<select className="h-9 w-full rounded-md border" />`],
    ["a state-bearing class constant", `const c = "h-9 w-full focus-visible:ring-2";`],
    ["a template literal split by a substitution", "const c = `h-9 ${x} disabled:opacity-50`;"],
    ["a className through an expression", `<button className={"h-9 px-4"}>Go</button>`],
  ])("reports %s", (_shape, code) => {
    expect(bare(controlHeightStrings(code, "fixture.tsx"))).toHaveLength(1);
  });

  it.each([
    ["a row-height map", `const ROW = { compact: "h-9", comfortable: "h-11" };`],
    ["a skeleton row", `<li className="flex h-9 items-center gap-4 px-3" />`],
    ["a paired control", `<button className="h-9 any-pointer-coarse:h-11 hover:bg-x">Go</button>`],
  ])("leaves %s alone", (_shape, code) => {
    expect(bare(controlHeightStrings(code, "fixture.tsx"))).toEqual([]);
  });
});
