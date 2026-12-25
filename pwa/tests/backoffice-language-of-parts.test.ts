import { existsSync, readFileSync, readdirSync, statSync } from "node:fs";
import path from "node:path";
import ts from "typescript";
import { describe, expect, it } from "vitest";
import { renderedLiterals } from "./_renderedLiterals";

/**
 * The back-office shell speaks the reader's language, so whatever inside it still writes English in its
 * source has to say so (WCAG 3.1.2, language of parts); otherwise a screen reader pronounces it as
 * Spanish. What counts as written English is a literal the hardcoded-copy gate counts, and two places
 * hold it:
 *
 * - a page, with the private files beside it. The declaration is `lang="en"` on the element the page, or
 *   a layout between it and the shell, returns at its root, on every path that returns one;
 * - a file of the shell itself (`_components/`, the layout client), which no page wraps. There each literal
 *   has to sit inside a `lang="en"` of its own file.
 *
 * Both are read from the AST, so a declaration in a comment or on a small part beside the copy is none.
 * An attribute on a component counts as reaching the document: whether the component forwards it is not
 * something this reads.
 *
 * A green does not see copy a page takes from outside its own folder, copy a portal renders outside the
 * declared element, a declaration left on one translated page of a section that still holds an English one,
 * nor a literal the hardcoded-copy gate is itself blind to.
 */
const BACKOFFICE = path.resolve(__dirname, "../src/app/backoffice");

type Component = ts.FunctionDeclaration | ts.ArrowFunction | ts.FunctionExpression;

function parse(source: string): ts.SourceFile {
  return ts.createSourceFile("f.tsx", source, ts.ScriptTarget.Latest, true, ts.ScriptKind.TSX);
}

function openingOf(node: ts.Node): ts.JsxOpeningLikeElement | null {
  if (ts.isJsxElement(node)) return node.openingElement;
  return ts.isJsxSelfClosingElement(node) ? node : null;
}

function isEnglish(opening: ts.JsxOpeningLikeElement): boolean {
  return opening.attributes.properties.some(
    (attribute) =>
      ts.isJsxAttribute(attribute) &&
      attribute.name.getText() === "lang" &&
      attribute.initializer !== undefined &&
      ts.isStringLiteral(attribute.initializer) &&
      attribute.initializer.text === "en",
  );
}

/** The values an expression can take, through the operators that only choose between them. */
function outcomes(expression: ts.Expression): ts.Expression[] {
  if (ts.isParenthesizedExpression(expression)) return outcomes(expression.expression);
  if (ts.isConditionalExpression(expression)) {
    return [...outcomes(expression.whenTrue), ...outcomes(expression.whenFalse)];
  }
  if (
    ts.isBinaryExpression(expression) &&
    expression.operatorToken.kind === ts.SyntaxKind.AmpersandAmpersandToken
  ) {
    return outcomes(expression.right);
  }
  return [expression];
}

/** What a component returns, on every path, leaving out the functions declared inside it. */
function returnedBy(component: Component): ts.Expression[] {
  const { body } = component;
  if (body === undefined) return [];
  if (!ts.isBlock(body)) return outcomes(body);
  const found: ts.Expression[] = [];
  const visit = (node: ts.Node): void => {
    if (ts.isFunctionLike(node)) return;
    if (ts.isReturnStatement(node) && node.expression) found.push(...outcomes(node.expression));
    ts.forEachChild(node, visit);
  };
  ts.forEachChild(body, visit);
  return found;
}

/** Whether everything a component draws hangs from an element that declares English. */
function rootIsEnglish(component: Component): boolean {
  const drawn = returnedBy(component).filter((value) => value.kind !== ts.SyntaxKind.NullKeyword);
  return (
    drawn.length > 0 &&
    drawn.every((value) => {
      const opening = openingOf(value);
      return opening !== null && isEnglish(opening);
    })
  );
}

/** The components a file declares at its top level, by the name its own JSX uses them under. */
function componentsOf(tree: ts.SourceFile): Map<string, Component> {
  const found = new Map<string, Component>();
  for (const statement of tree.statements) {
    if (ts.isFunctionDeclaration(statement) && statement.name) {
      found.set(statement.name.text, statement);
    } else if (ts.isVariableStatement(statement)) {
      for (const { name, initializer } of statement.declarationList.declarations) {
        if (!ts.isIdentifier(name) || !initializer) continue;
        if (ts.isArrowFunction(initializer) || ts.isFunctionExpression(initializer)) {
          found.set(name.text, initializer);
        }
      }
    }
  }
  return found;
}

/** The literals of a file that no `lang="en"` of the same file encloses, however they are composed there. */
function undeclaredLiterals(source: string): string[] {
  const tree = parse(source);
  const components = componentsOf(tree);

  const usesOf = (name: string): ts.Node[] => {
    const found: ts.Node[] = [];
    const visit = (node: ts.Node): void => {
      if (openingOf(node)?.tagName.getText() === name) found.push(node);
      ts.forEachChild(node, visit);
    };
    visit(tree);
    return found;
  };

  const covered = (from: ts.Node, passed: ReadonlySet<string>): boolean => {
    for (let node = from; !ts.isSourceFile(node); node = node.parent) {
      const opening = openingOf(node);
      if (opening !== null) {
        const frame = components.get(opening.tagName.getText());
        if (isEnglish(opening) || (frame !== undefined && rootIsEnglish(frame))) return true;
      }
      for (const [name, component] of components) {
        if (component !== node) continue;
        const uses = passed.has(name) ? [] : usesOf(name);
        return uses.length > 0 && uses.every((use) => covered(use, new Set([...passed, name])));
      }
    }
    return false;
  };

  return renderedLiterals("f.tsx", source)
    .filter(({ start }) => {
      let node: ts.Node = tree;
      for (;;) {
        const inner = ts.forEachChild(node, (child) =>
          child.getStart() <= start && start < child.end ? child : undefined,
        );
        if (inner === undefined) return !covered(node, new Set());
        node = inner;
      }
    })
    .map(({ text }) => text);
}

function defaultExport(source: string): Component | null {
  const tree = parse(source);
  for (const statement of tree.statements) {
    if (
      ts.isFunctionDeclaration(statement) &&
      statement.modifiers?.some((modifier) => modifier.kind === ts.SyntaxKind.DefaultKeyword)
    ) {
      return statement;
    }
    if (ts.isExportAssignment(statement) && ts.isIdentifier(statement.expression)) {
      return componentsOf(tree).get(statement.expression.text) ?? null;
    }
  }
  return null;
}

function declaresAtRoot(source: string): boolean {
  const component = defaultExport(source);
  return component !== null && rootIsEnglish(component);
}

function tsxWithin(directory: string): string[] {
  return readdirSync(directory).flatMap((entry) => {
    const full = path.join(directory, entry);
    if (statSync(full).isDirectory()) return tsxWithin(full);
    return entry.endsWith(".tsx") ? [full] : [];
  });
}

function pagesUnder(directory: string): string[] {
  return readdirSync(directory).flatMap((entry) => {
    const full = path.join(directory, entry);
    if (statSync(full).isDirectory()) return entry.startsWith("_") ? [] : pagesUnder(full);
    return entry === "page.tsx" ? [full] : [];
  });
}

/** The page and every file of the private folders beside it. The root page's belong to the shell. */
function ownFiles(page: string): string[] {
  const beside = path.dirname(page);
  if (beside === BACKOFFICE) return [page];
  const privates = readdirSync(beside).filter((entry) => entry.startsWith("_"));
  return [page, ...privates.flatMap((folder) => tsxWithin(path.join(beside, folder)))];
}

const read = (file: string): string => readFileSync(file, "utf8");

function writesEnglish(page: string): boolean {
  return ownFiles(page).some((file) => undeclaredLiterals(read(file)).length > 0);
}

function declaresEnglish(page: string): boolean {
  if (declaresAtRoot(read(page))) return true;
  for (let dir = path.dirname(page); dir !== BACKOFFICE; dir = path.dirname(dir)) {
    const layout = path.join(dir, "layout.tsx");
    if (existsSync(layout) && declaresAtRoot(read(layout))) return true;
  }
  return false;
}

const PAGES = pagesUnder(BACKOFFICE).sort();
const SHELL = [
  ...readdirSync(BACKOFFICE)
    .filter((entry) => entry.endsWith(".tsx"))
    .map((entry) => path.join(BACKOFFICE, entry)),
  ...tsxWithin(path.join(BACKOFFICE, "_components")),
];
const named = (files: string[]): string[] => files.map((file) => path.relative(BACKOFFICE, file));

describe("a declaration of language is read where it applies", () => {
  it.each([
    [
      "the element returned",
      `export default function P() { return <div lang="en">Hi</div>; }`,
      true,
    ],
    ["nothing beside it", `export default function P() { return <div>Hi</div>; }`, false],
    ["a comment", `export default function P() { return <div>{/* lang="en" */}Hi</div>; }`, false],
    [
      "a small part of it",
      `export default function P() { return <div><span lang="en">x</span>Hi</div>; }`,
      false,
    ],
    [
      "one of two paths",
      `export default function P() { if (x) return <p>Hi</p>; return <p lang="en">Hi</p>; }`,
      false,
    ],
    [
      "the only path that draws",
      `export default function P() { if (x) return null; return <p lang="en">Hi</p>; }`,
      true,
    ],
    ["another language", `export default function P() { return <div lang="es">Hi</div>; }`, false],
  ])("on a page: %s", (_case, source, declared) => {
    expect(declaresAtRoot(source)).toBe(declared);
  });

  const FRAME = `function Frame({ children }) { return <section lang="en">{children}</section>; }`;
  it.each([
    ["inside a declared element", `function A() { return <p lang="en"><b>Hi</b></p>; }`, []],
    ["beside a declared element", `function A() { return <p><b lang="en">x</b>Hi</p>; }`, ["Hi"]],
    ["inside a frame of the file", `${FRAME} function A() { return <Frame>Hi</Frame>; }`, []],
    [
      "in a component used only inside one",
      `function B() { return <i>Hi</i>; } function A() { return <p lang="en"><B /></p>; }`,
      [],
    ],
    [
      "in a component also used outside one",
      `function B() { return <i>Hi</i>; } function A() { return <div><p lang="en"><B /></p><B /></div>; }`,
      ["Hi"],
    ],
    ["in a component nobody here uses", `export function A() { return <i>Hi</i>; }`, ["Hi"]],
  ])("in the shell: %s", (_case, source, undeclared) => {
    expect(undeclaredLiterals(source)).toEqual(undeclared);
  });
});

describe("the back office declares the language each part is written in", () => {
  it("reads every kind of file, so no claim below holds over nothing", () => {
    expect(PAGES.filter(writesEnglish).length).toBeGreaterThan(5);
    expect(PAGES.filter((page) => !writesEnglish(page)).length).toBeGreaterThan(30);
    expect(named(SHELL)).toContain("BackOfficeLayoutClient.tsx");
    expect(named(SHELL)).toContain("_components/RecoveryEnrolmentGate.tsx");
  });

  it("marks every page that writes English as English", () => {
    expect(named(PAGES.filter((page) => writesEnglish(page) && !declaresEnglish(page)))).toEqual(
      [],
    );
  });

  it("declares nothing English that holds no English page, so a translated surface keeps no old one", () => {
    const declarations = PAGES.flatMap((page) => {
      const layout = path.join(path.dirname(page), "layout.tsx");
      return [page, ...(existsSync(layout) ? [layout] : [])];
    }).filter((file) => path.dirname(file) !== BACKOFFICE && declaresAtRoot(read(file)));
    const idle = declarations.filter((file) => {
      const covers = path.basename(file) === "page.tsx" ? [file] : pagesUnder(path.dirname(file));
      return !covers.some(writesEnglish);
    });

    expect(declarations.length).toBeGreaterThan(5);
    expect(named(idle)).toEqual([]);
  });

  it("marks every English part of the shell as English", () => {
    const silent = SHELL.flatMap((file) =>
      undeclaredLiterals(read(file)).map((text) => `${path.relative(BACKOFFICE, file)}: ${text}`),
    );
    expect(silent).toEqual([]);
  });

  it("does not mark the shell, whose words follow the reader", () => {
    expect(declaresAtRoot(read(path.join(BACKOFFICE, "layout.tsx")))).toBe(false);
  });
});
