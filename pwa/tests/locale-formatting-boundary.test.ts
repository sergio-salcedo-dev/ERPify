import { readFileSync, readdirSync } from "node:fs";
import path from "node:path";
import ts from "typescript";
import { describe, expect, it } from "vitest";

/**
 * A date, a number or an amount a person reads is written in the language of the words around it. That
 * holds only while three things do, and each is read from the AST here:
 *
 * - formatting has two owners, the date-time provider and the number formatter. Anything else that
 *   formats (`Intl`, `toLocale*`, `localeCompare`, `toFixed`, `date-fns`) picks a language of its own, or
 *   the runtime's, which differs between the server and the browser;
 * - a component gets them from `useDateTimeProvider()` / `useNumberFormatter()`. The `dateTimeProvider`
 *   instance speaks English whatever the page does, so it is only for parsing and arithmetic;
 * - the language the hooks answer in is the one the surface declares. `<SurfaceLanguage>` declares it to
 *   them and to assistive technology at once; a bare `lang="en"` declares it to the second only, so it may
 *   wrap words and never a component that could format. The hooks read the declarations ABOVE the caller,
 *   so the file that writes a declaration does not call them.
 *
 * A green does not see a unit glued on by hand (`${n}%`, `${n} €`), a language passed as a computed value,
 * an element made with `createElement`, or a machine value that should not have been formatted at all.
 */
const SRC = path.resolve(__dirname, "../src");

const DATE_ADAPTER = "context/shared/date-time-provider/infrastructure/DateFnsDateTimeProvider.ts";
const NUMBER_ADAPTER = "context/shared/number-formatter/infrastructure/IntlNumberFormatter.ts";
const REGIONS = "context/shared/i18n/domain/formattingLocale.ts";
const ADAPTER_FOLDERS =
  /^context\/shared\/(?:date-time-provider|number-formatter)\/infrastructure\//;

const PROVIDER_MODULE = "@/context/shared/date-time-provider/infrastructure";
const SINGLETON = "dateTimeProvider";
const HOOKS = new Set(["useDateTimeProvider", "useNumberFormatter"]);
const ADAPTERS = new Set(["DateFnsDateTimeProvider", "IntlNumberFormatter"]);
const DECLARATION = "SurfaceLanguage";

const RUNTIME_FORMATTING =
  /^(?:toLocale\w*|localeCompare|toFixed|toPrecision|toDateString|toTimeString|toUTCString)$/;
const DATE_LIBRARY = /^date-fns(?:\/|$)/;
const REGION_TAG = /^[a-z]{2,3}(?:-[A-Z][a-z]{3})?-(?:[A-Z]{2}|\d{3})$/;

/** What the instance may be asked: everything that writes nothing a person reads. */
function isLanguageFree(method: string): boolean {
  return method === "formatToISO" || !/^(?:format|dateInput)/.test(method);
}

function declaredLanguage(opening: ts.JsxOpeningLikeElement): boolean {
  return opening.attributes.properties.some((attribute) => {
    if (!ts.isJsxAttribute(attribute) || attribute.name.getText() !== "lang") return false;
    const { initializer } = attribute;
    if (initializer === undefined) return false;
    if (ts.isStringLiteral(initializer)) return true;
    const value = ts.isJsxExpression(initializer) ? initializer.expression : undefined;
    return (
      value !== undefined &&
      (ts.isStringLiteralLike(value) || /^Locale\.[A-Z]+$/.test(value.getText()))
    );
  });
}

/** The components of the file that this project wrote and that are more than a `components/ui` primitive. */
function ownComponents(tree: ts.SourceFile): Set<string> {
  const names = new Set<string>();
  for (const statement of tree.statements) {
    if (ts.isFunctionDeclaration(statement) && statement.name) names.add(statement.name.text);
    if (ts.isVariableStatement(statement)) {
      for (const { name, initializer } of statement.declarationList.declarations) {
        if (initializer && ts.isFunctionLike(initializer)) names.add(name.getText());
      }
    }
    if (!ts.isImportDeclaration(statement) || !ts.isStringLiteral(statement.moduleSpecifier)) {
      continue;
    }
    const from = statement.moduleSpecifier.text;
    if (!/^(?:@\/|\.)/.test(from) || from.startsWith("@/components/ui/")) continue;
    const { name, namedBindings } = statement.importClause ?? {};
    if (name) names.add(name.text);
    if (namedBindings && ts.isNamedImports(namedBindings)) {
      for (const element of namedBindings.elements) names.add(element.name.text);
    }
  }
  return names;
}

function violations(file: string, source: string): string[] {
  const tree = ts.createSourceFile(file, source, ts.ScriptTarget.Latest, true, ts.ScriptKind.TSX);
  const own = ownComponents(tree);
  const found: string[] = [];
  let declares = false;
  let asksForFormatter = false;

  const wrapsMoreThanWords = (element: ts.Node): boolean => {
    let more = false;
    const visit = (node: ts.Node): void => {
      if (ts.isIdentifier(node) && node.text === "children") more = true;
      if (
        (ts.isJsxOpeningElement(node) || ts.isJsxSelfClosingElement(node)) &&
        own.has(node.tagName.getText())
      ) {
        more = true;
      }
      ts.forEachChild(node, visit);
    };
    visit(element);
    return more;
  };

  const checkSingleton = (node: ts.Identifier): void => {
    const { parent } = node;
    if (ts.isImportSpecifier(parent)) {
      if (parent.propertyName) found.push(`${SINGLETON} under another name`);
      return;
    }
    const asked =
      ts.isPropertyAccessExpression(parent) && parent.expression === node ? parent.name.text : null;
    if (asked === null) found.push(`${SINGLETON} handed on`);
    else if (!isLanguageFree(asked)) found.push(`${SINGLETON}.${asked}`);
  };

  const visit = (node: ts.Node): void => {
    if (ts.isIdentifier(node)) {
      const { text } = node;
      if (text === "Intl" && file !== DATE_ADAPTER && file !== NUMBER_ADAPTER) found.push(text);
      if (RUNTIME_FORMATTING.test(text)) found.push(text);
      if (ADAPTERS.has(text) && !ADAPTER_FOLDERS.test(file)) found.push(text);
      if (HOOKS.has(text)) asksForFormatter = true;
      if (text === SINGLETON && !ADAPTER_FOLDERS.test(file)) checkSingleton(node);
    }
    if (ts.isStringLiteralLike(node)) {
      const { text } = node;
      if (DATE_LIBRARY.test(text) && file !== DATE_ADAPTER) found.push(text);
      if (REGION_TAG.test(text) && file !== REGIONS) found.push(text);
      if (
        ts.isElementAccessExpression(node.parent) &&
        (text === "Intl" || RUNTIME_FORMATTING.test(text))
      ) {
        found.push(text);
      }
      if (text === PROVIDER_MODULE) {
        const from = node.parent;
        const named =
          ts.isImportDeclaration(from) &&
          from.importClause?.namedBindings !== undefined &&
          ts.isNamedImports(from.importClause.namedBindings);
        if (!named) found.push(`${PROVIDER_MODULE} whole`);
      }
    }
    const opening = ts.isJsxElement(node)
      ? node.openingElement
      : ts.isJsxSelfClosingElement(node)
        ? node
        : null;
    if (opening !== null && declaredLanguage(opening)) {
      declares = true;
      if (opening.tagName.getText() !== DECLARATION && wrapsMoreThanWords(node)) {
        found.push(`<${opening.tagName.getText()} lang> around a component`);
      }
    }
    ts.forEachChild(node, visit);
  };
  visit(tree);
  if (declares && asksForFormatter) found.push("a formatter asked for above the declaration");
  return found;
}

const FILES = readdirSync(SRC, { recursive: true, encoding: "utf8" })
  .filter((entry) => /\.tsx?$/.test(entry))
  .map((entry) => entry.split(path.sep).join("/"))
  .sort();

const read = (file: string): string => readFileSync(path.join(SRC, file), "utf8");

const FROM_PROVIDER = `import { dateTimeProvider } from "${PROVIDER_MODULE}";`;

describe("what the gate refuses", () => {
  it.each([
    ["an Intl formatter", `new Intl.DateTimeFormat("en")`, ["Intl"]],
    ["Intl through the global", `globalThis.Intl.Collator`, ["Intl"]],
    ["Intl by a computed name", `globalThis["Intl"]`, ["Intl"]],
    ["Intl under another name", `const { Collator } = Intl`, ["Intl"]],
    ["a bare toLocaleString", `new Date().toLocaleString()`, ["toLocaleString"]],
    ["toLocaleDateString by a computed name", `d["toLocaleDateString"]()`, ["toLocaleDateString"]],
    ["an optional call", `d?.toLocaleTimeString()`, ["toLocaleTimeString"]],
    ["a collation in the runtime's language", `a.localeCompare(b)`, ["localeCompare"]],
    ["a decimal written with a dot", `size.toFixed(1)`, ["toFixed"]],
    ["a region written in place", `const tag = "es-ES"`, ["es-ES"]],
    ["a region in a template", "const tag = `en-GB`", ["en-GB"]],
    ["the date library", `import { format } from "date-fns"`, ["date-fns"]],
    ["the date library, loaded late", `import("date-fns/locale/es")`, ["date-fns/locale/es"]],
    ["an adapter built in place", `new IntlNumberFormatter(Locale.ES)`, ["IntlNumberFormatter"]],
    [
      "the instance writing a date",
      `${FROM_PROVIDER} dateTimeProvider.formatIsoToRelative(iso)`,
      ["dateTimeProvider.formatIsoToRelative"],
    ],
    [
      "the instance handed on",
      `${FROM_PROVIDER} chips(filter, dateTimeProvider)`,
      ["dateTimeProvider handed on"],
    ],
    [
      "the instance under another name",
      `import { dateTimeProvider as dates } from "${PROVIDER_MODULE}";`,
      ["dateTimeProvider under another name"],
    ],
    [
      "the module whole",
      `import * as provider from "${PROVIDER_MODULE}";`,
      [`${PROVIDER_MODULE} whole`],
    ],
    [
      "a bare declaration around the page",
      `export default function L({ children }) { return <div lang="en">{children}</div>; }`,
      ["<div lang> around a component"],
    ],
    [
      "a bare declaration around a component",
      `import { Dates } from "./Dates"; const a = <p lang={Locale.EN}><Dates /></p>;`,
      ["<p lang> around a component"],
    ],
    [
      "a formatter asked for above its declaration",
      `function A() { const d = useDateTimeProvider(); return <SurfaceLanguage lang="en">{d.now()}</SurfaceLanguage>; }`,
      ["a formatter asked for above the declaration"],
    ],
  ])("%s", (_case, source, expected) => {
    expect(violations("app/planted.tsx", source)).toEqual(expected);
  });

  it.each([
    ["a mention in a comment", `/* toLocaleString("en-GB") */ // Intl`],
    ["a word in a sentence", `const copy = "Intl and en-GB are words here";`],
    [
      "the instance parsing and writing for a machine",
      `${FROM_PROVIDER} dateTimeProvider.formatToISO(dateTimeProvider.parseISO(iso))`,
    ],
    ["a bare declaration around words", `const a = <p lang="en">Hi <b>there</b></p>;`],
    [
      "a bare declaration around a primitive",
      `import { Button } from "@/components/ui/button"; const a = <p lang="en"><Button>Hi</Button></p>;`,
    ],
    [
      "the declaration the formatters read",
      `export default function L({ children }) { return <SurfaceLanguage lang="en">{children}</SurfaceLanguage>; }`,
    ],
  ])("and not %s", (_case, source) => {
    expect(violations("app/planted.tsx", source)).toEqual([]);
  });
});

describe("formatting has two owners, and they follow the surface", () => {
  it("reads the whole tree, the two owners included", () => {
    expect(FILES.length).toBeGreaterThan(500);
    for (const adapter of [DATE_ADAPTER, NUMBER_ADAPTER]) {
      expect(violations(`app/${adapter}`, read(adapter))).toContain("Intl");
    }
    expect(violations("app/regions.ts", read(REGIONS))).toEqual(["en-GB", "es-ES"]);
  });

  it("finds nothing outside them", () => {
    const found = FILES.flatMap((file) =>
      violations(file, read(file)).map((what) => `${file}: ${what}`),
    );
    expect(found).toEqual([]);
  });
});
