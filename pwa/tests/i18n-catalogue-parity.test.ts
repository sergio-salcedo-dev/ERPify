import { readFileSync } from "node:fs";
import { parse, TYPE, type MessageFormatElement } from "@formatjs/icu-messageformat-parser";
import ts from "typescript";
import { describe, expect, it } from "vitest";
import { SUPPORTED_LOCALES, Locale } from "@/context/shared/i18n/domain/Locale";
import { CATALOGUES } from "@/context/shared/i18n/infrastructure/catalogues";
import {
  entriesOf,
  flatCatalogueOf,
  localesOnDisk,
  namespacesOf,
  readCatalogue,
  relativeToPwa,
  sourceFiles,
  SRC_ROOT,
} from "./_catalogues";

/**
 * Every locale answers the same keys with the same arguments, and every key is one the application asks for.
 *
 * English is the source of the key set and nothing falls back at runtime: a key missing from a locale
 * renders its own path on the page. So the state has to be unreachable rather than handled, and this gate
 * is what makes it so. Its universe is the files under `messages/` and the `Locale` allowlist — never a
 * list kept here — and it is checked in both directions at every step.
 *
 * **Catalogues.** The locale directories are exactly the supported locales; each holds the same namespace
 * files and nothing else; the registry the application imports holds exactly what is on disk; the key
 * sets are identical; every value is a non-empty string; and each message takes the same ICU arguments
 * in every locale — same names, same kinds, same `select` branches. Plural *categories* are deliberately
 * not compared, because they belong to the language (English has `one`/`other`, other languages more):
 * the argument and `other` are required, the rest is the translator's. A message holding a tag is
 * refused outright: no catalogue value is rendered as markup.
 *
 * **Usage** ({@link translationUsage}). Every key is asked for somewhere in `src/`, and every key asked
 * for exists. The walk reads the TypeScript AST and follows exactly one shape — a translator bound to a
 * name by `useTranslations(…)` / `getTranslations(…)` and called with a literal key. Everything it cannot
 * follow fails closed rather than being skipped: a computed key or namespace, a translator handed to
 * another function, a second namespace under one name, `t.rich` / `t.markup` / `t.raw`, and any import
 * from the library outside {@link FOLLOWED_IMPORTS}.
 *
 * **What a green does not prove.** That a translation is correct, natural or consistent; that a key is
 * asked for on a path anyone reaches; that copy still written as a literal is translated (the
 * hardcoded-copy gate counts those); or that two plural forms say the same thing. A dynamic key is not
 * supported at all yet — the day a surface needs one, it is admitted here as a template over a union this
 * gate enumerates, not by loosening the rule.
 */
const SOURCE_EXTENSIONS = new Set([".ts", ".tsx"]);
/** The walk must be reading the application, not a narrowed corner of it. */
const SOURCE_FILE_FLOOR = 500;

const LIBRARY = /^(?:next-intl|use-intl)(?:\/|$)/;
const TRANSLATOR_FACTORIES = new Set(["useTranslations", "getTranslations"]);
/** What `src/` may import from the library. Anything else reaches messages by a road this gate cannot see. */
const FOLLOWED_IMPORTS: ReadonlyMap<string, ReadonlySet<string>> = new Map([
  ["next-intl", new Set(["useTranslations", "NextIntlClientProvider"])],
  ["next-intl/server", new Set(["getTranslations", "getLocale", "getRequestConfig"])],
]);
/** Translator members that take a key the way a call does. */
const KEY_METHODS = new Set(["has"]);

interface Usage {
  keys: string[];
  findings: string[];
}

function literalText(node: ts.Node | undefined): string | null {
  return node !== undefined &&
    (ts.isStringLiteral(node) || ts.isNoSubstitutionTemplateLiteral(node))
    ? node.text
    : null;
}

/** The namespace a factory call binds: `""` for none, `null` when it cannot be read statically. */
function namespaceOf(call: ts.CallExpression): string | null {
  const [argument] = call.arguments;
  if (argument === undefined) return "";
  const literal = literalText(argument);
  if (literal !== null) return literal;
  if (!ts.isObjectLiteralExpression(argument)) return null;
  const property = argument.properties.find(
    (candidate): candidate is ts.PropertyAssignment =>
      ts.isPropertyAssignment(candidate) &&
      ts.isIdentifier(candidate.name) &&
      candidate.name.text === "namespace",
  );
  return property === undefined ? "" : literalText(property.initializer);
}

/**
 * The catalogue keys one source file asks for, and everything in it this walk refuses to guess about.
 */
export function translationUsage(file: string, text: string): Usage {
  const source = ts.createSourceFile(file, text, ts.ScriptTarget.Latest, true);
  const usage: Usage = { keys: [], findings: [] };
  const at = (node: ts.Node): string =>
    `${file}:${source.getLineAndCharacterOfPosition(node.getStart()).line + 1}`;
  const refuse = (node: ts.Node, why: string): void => {
    usage.findings.push(`${at(node)} ${why}`);
  };

  const factories = new Set<string>();
  for (const statement of source.statements) {
    if (!ts.isImportDeclaration(statement) || !ts.isStringLiteral(statement.moduleSpecifier)) {
      continue;
    }
    const specifier = statement.moduleSpecifier.text;
    const clause = statement.importClause;
    if (!LIBRARY.test(specifier) || clause === undefined || clause.isTypeOnly) continue;
    const followed = FOLLOWED_IMPORTS.get(specifier);
    const named = clause.namedBindings;
    if (
      followed === undefined ||
      clause.name !== undefined ||
      !named ||
      !ts.isNamedImports(named)
    ) {
      refuse(statement, `imports "${specifier}" in a form this gate does not follow`);
      continue;
    }
    for (const element of named.elements) {
      if (element.isTypeOnly) continue;
      const imported = (element.propertyName ?? element.name).text;
      if (!followed.has(imported)) {
        refuse(element, `imports ${imported} from "${specifier}", which this gate does not follow`);
      } else if (TRANSLATOR_FACTORIES.has(imported)) {
        factories.add(element.name.text);
      }
    }
  }

  // First pass: every translator, by the name it is bound to.
  const namespaces = new Map<string, Set<string>>();
  const declarations = new Set<ts.Node>();
  const bind = (node: ts.Node): void => {
    if (
      ts.isCallExpression(node) &&
      ts.isIdentifier(node.expression) &&
      factories.has(node.expression.text)
    ) {
      const holder = ts.isAwaitExpression(node.parent) ? node.parent.parent : node.parent;
      const namespace = namespaceOf(node);
      if (!ts.isVariableDeclaration(holder) || !ts.isIdentifier(holder.name)) {
        refuse(node, "creates a translator that is not bound to a plain name");
      } else if (namespace === null) {
        refuse(node, "binds a translator to a namespace that is not a literal");
      } else {
        declarations.add(holder.name);
        namespaces.set(
          holder.name.text,
          (namespaces.get(holder.name.text) ?? new Set()).add(namespace),
        );
      }
    }
    ts.forEachChild(node, bind);
  };
  bind(source);

  for (const [name, bound] of namespaces) {
    if (bound.size > 1) {
      usage.findings.push(
        `${file} binds "${name}" to the namespaces ${[...bound].sort().join(", ")}; give each its own name`,
      );
    }
  }

  const record = (name: string, call: ts.CallExpression): void => {
    const key = literalText(call.arguments[0]);
    if (key === null) {
      refuse(call, "asks for a key that is not a literal");
      return;
    }
    for (const namespace of namespaces.get(name) ?? []) {
      usage.keys.push(namespace === "" ? key : `${namespace}.${key}`);
    }
  };

  /** A hook's dependency array names the translator without doing anything with it. */
  const isHookDependency = (node: ts.Identifier): boolean => {
    const array = node.parent;
    const call = array.parent;
    return (
      ts.isArrayLiteralExpression(array) &&
      ts.isCallExpression(call) &&
      ts.isIdentifier(call.expression) &&
      /^use[A-Z]/.test(call.expression.text)
    );
  };

  // Second pass: every mention of a translator's name is a call with a literal key, or it is refused.
  const follow = (node: ts.Node): void => {
    if (ts.isIdentifier(node) && namespaces.has(node.text) && !declarations.has(node)) {
      const parent = node.parent;
      const isMemberName =
        (ts.isPropertyAccessExpression(parent) && parent.name === node) ||
        (ts.isPropertyAssignment(parent) && parent.name === node) ||
        ts.isJsxAttribute(parent) ||
        ts.isTypeReferenceNode(parent);
      if (isMemberName || isHookDependency(node)) {
        // Not the translator: a member that merely shares its name, or a dependency list.
      } else if (ts.isCallExpression(parent) && parent.expression === node) {
        record(node.text, parent);
      } else if (ts.isPropertyAccessExpression(parent) && parent.expression === node) {
        const call = parent.parent;
        if (
          KEY_METHODS.has(parent.name.text) &&
          ts.isCallExpression(call) &&
          call.expression === parent
        ) {
          record(node.text, call);
        } else {
          refuse(parent, `uses ${node.text}.${parent.name.text}, which this gate does not follow`);
        }
      } else {
        refuse(
          node,
          `hands the translator "${node.text}" on, or shadows it; call it where it is bound`,
        );
      }
    }
    ts.forEachChild(node, follow);
  };
  follow(source);

  return usage;
}

/** The arguments a message takes, as comparable strings, and why it is refused if it is. */
export function icuSignature(message: string): { signature: string[]; refusal: string | null } {
  let elements: MessageFormatElement[];
  try {
    elements = parse(message);
  } catch (error) {
    return {
      signature: [],
      refusal: `is not valid ICU MessageFormat (${(error as Error).message})`,
    };
  }
  const signature = new Set<string>();
  let refusal: string | null = null;
  const walk = (nodes: readonly MessageFormatElement[]): void => {
    for (const node of nodes) {
      switch (node.type) {
        case TYPE.literal:
        case TYPE.pound:
          break;
        case TYPE.tag:
          refusal = `holds the tag <${node.value}>; no catalogue value is rendered as markup`;
          break;
        case TYPE.select: {
          const branches = Object.keys(node.options).sort();
          signature.add(`${node.value}: select [${branches.join(", ")}]`);
          for (const branch of branches) walk(node.options[branch]?.value ?? []);
          break;
        }
        case TYPE.plural: {
          signature.add(`${node.value}: plural (${node.pluralType ?? "cardinal"})`);
          if (!("other" in node.options))
            refusal = `has a plural on {${node.value}} with no "other"`;
          for (const option of Object.values(node.options)) walk(option.value);
          break;
        }
        default:
          signature.add(`${node.value}: ${TYPE[node.type]}`);
      }
    }
  };
  walk(elements);
  return { signature: [...signature].sort(), refusal };
}

const difference = <T>(from: Iterable<T>, minus: ReadonlySet<T>): T[] =>
  [...from].filter((item) => !minus.has(item));

const SOURCE = Locale.EN;
const sourceCatalogue = flatCatalogueOf(SOURCE);
const files = sourceFiles(SRC_ROOT, SOURCE_EXTENSIONS);
const usages = files.map((file) =>
  translationUsage(relativeToPwa(file), readFileSync(file, "utf8")),
);

describe("the catalogues on disk", () => {
  it("are read from a universe that is really there", () => {
    expect(namespacesOf(SOURCE).length).toBeGreaterThan(0);
    expect(sourceCatalogue.messages.size).toBeGreaterThan(0);
    expect(files.length).toBeGreaterThan(SOURCE_FILE_FLOOR);
    expect(files.some((file) => relativeToPwa(file).startsWith("src/app/"))).toBe(true);
    expect(usages.some((usage) => usage.keys.length > 0)).toBe(true);
  });

  it("hold one directory per supported locale, and no other", () => {
    expect(localesOnDisk()).toEqual([...SUPPORTED_LOCALES].sort());
  });

  it("hold the same namespace files in every locale, and nothing else", () => {
    const expected = namespacesOf(SOURCE).map((namespace) => `${namespace}.json`);

    for (const locale of SUPPORTED_LOCALES) {
      expect({ locale, entries: entriesOf(locale) }).toEqual({ locale, entries: expected });
    }
  });

  it("are exactly what the application's registry imports", () => {
    for (const locale of SUPPORTED_LOCALES) {
      const onDisk = Object.fromEntries(
        namespacesOf(locale).map((namespace) => [namespace, readCatalogue(locale, namespace)]),
      );

      expect({ locale, catalogue: CATALOGUES[locale] }).toEqual({ locale, catalogue: onDisk });
    }
  });

  it("answer the same keys in every locale", () => {
    const sourceKeys = new Set(sourceCatalogue.messages.keys());

    for (const locale of SUPPORTED_LOCALES) {
      const keys = new Set(flatCatalogueOf(locale).messages.keys());

      expect({
        locale,
        missing: difference(sourceKeys, keys),
        unknown: difference(keys, sourceKeys),
      }).toEqual({ locale, missing: [], unknown: [] });
    }
  });

  it("hold a non-empty message under every key", () => {
    for (const locale of SUPPORTED_LOCALES) {
      const { messages, malformed } = flatCatalogueOf(locale);
      const empty = [...messages]
        .filter(([, message]) => message.trim() === "")
        .map(([key]) => key);

      expect({ locale, malformed, empty }).toEqual({ locale, malformed: [], empty: [] });
    }
  });

  it("take the same ICU arguments in every locale, and hold no markup", () => {
    const problems: string[] = [];
    for (const [key, message] of sourceCatalogue.messages) {
      const expected = icuSignature(message);
      for (const locale of SUPPORTED_LOCALES) {
        const translated = flatCatalogueOf(locale).messages.get(key);
        if (translated === undefined) continue;
        const actual = icuSignature(translated);
        if (actual.refusal !== null) problems.push(`${locale}:${key} ${actual.refusal}`);
        if (actual.signature.join("; ") !== expected.signature.join("; ")) {
          problems.push(
            `${locale}:${key} takes [${actual.signature.join("; ")}] where ${SOURCE} takes [${expected.signature.join("; ")}]`,
          );
        }
      }
    }

    expect(problems).toEqual([]);
  });
});

describe("the keys src/ asks for", () => {
  it("are asked for in a way this gate can follow", () => {
    expect(usages.flatMap((usage) => usage.findings)).toEqual([]);
  });

  it("are exactly the keys the catalogues hold: none unused, none missing", () => {
    const asked = new Set(usages.flatMap((usage) => usage.keys));
    const held = new Set(sourceCatalogue.messages.keys());

    expect({ unused: difference(held, asked), missing: difference(asked, held) }).toEqual({
      unused: [],
      missing: [],
    });
  });
});

describe("the usage walk", () => {
  const usageOf = (body: string): Usage =>
    translationUsage(
      "planted.tsx",
      `import { useTranslations } from "next-intl";\nexport function Planted() {\n${body}\n}`,
    );

  it("reads a literal key under its namespace", () => {
    expect(usageOf(`const t = useTranslations("auth"); return t("login.title");`)).toEqual({
      keys: ["auth.login.title"],
      findings: [],
    });
  });

  it("reads a key asked for with arguments, with `has`, and from a nested closure", () => {
    const usage = usageOf(
      `const t = useTranslations("auth");
       const label = () => t("a.b", { max: 1 });
       return t.has("c") ? label() : null;`,
    );

    expect(usage).toEqual({ keys: ["auth.a.b", "auth.c"], findings: [] });
  });

  it("reads a server translator, awaited, and one bound without a namespace", () => {
    const usage = translationUsage(
      "planted.ts",
      `import { getTranslations as translator } from "next-intl/server";
       export async function title() {
         const t = await translator({ locale: "es", namespace: "auth" });
         const root = await translator();
         return t("login.title") + root("auth.login.submit");
       }`,
    );

    expect(usage).toEqual({ keys: ["auth.login.title", "auth.login.submit"], findings: [] });
  });

  it("lets a hook's dependency list name the translator", () => {
    const usage = usageOf(
      `const t = useTranslations("auth"); useEffect(() => { t("a"); }, [t]); return null;`,
    );

    expect(usage).toEqual({ keys: ["auth.a"], findings: [] });
  });

  it.each([
    ["a computed key", `const t = useTranslations("auth"); return t(\`login.\${field}\`);`],
    ["a key held in a variable", `const t = useTranslations("auth"); return t(key);`],
    ["a computed namespace", `const t = useTranslations(namespace); return t("a");`],
    [
      "a namespace computed inside the options",
      `const t = useTranslations({ namespace: area }); return t("a");`,
    ],
    ["a translator handed to a helper", `const t = useTranslations("auth"); return label(t);`],
    ["a translator that is never named", `return useTranslations("auth")("login.title");`],
    ["rich text", `const t = useTranslations("auth"); return t.rich("a", { b: (c) => c });`],
    ["a raw message", `const t = useTranslations("auth"); return t.raw("a");`],
    [
      "one name bound to two namespaces",
      `const t = useTranslations("auth"); if (x) { const t = useTranslations("shell"); t("a"); } return t("b");`,
    ],
    [
      "a parameter shadowing the translator",
      `const t = useTranslations("auth"); return items.map((t) => t.name);`,
    ],
  ])("refuses %s", (_case, body) => {
    expect(usageOf(body).findings).not.toEqual([]);
  });

  it.each([
    ["the raw messages", `import { useMessages } from "next-intl";`],
    ["a translator built outside React", `import { createTranslator } from "next-intl";`],
    ["the whole module", `import * as intl from "next-intl";`],
    ["the engine underneath", `import { useTranslations } from "use-intl";`],
    ["another entry of the library", `import { createNavigation } from "next-intl/navigation";`],
  ])("refuses an import of %s", (_case, statement) => {
    expect(translationUsage("planted.ts", statement).findings).not.toEqual([]);
  });

  it("ignores a type-only import, and a file that never touches the library", () => {
    expect(translationUsage("a.ts", `import type { Messages } from "next-intl";`).findings).toEqual(
      [],
    );
    expect(translationUsage("b.ts", `const t = (key: string) => key; t(name);`)).toEqual({
      keys: [],
      findings: [],
    });
  });
});

describe("the ICU reading", () => {
  const same = (a: string, b: string): boolean =>
    icuSignature(a).signature.join("; ") === icuSignature(b).signature.join("; ");

  it("matches a translation that takes the same arguments in another order", () => {
    expect(same("{count, number} of {total}", "De {total}, {count, number}")).toBe(true);
  });

  it.each([
    ["a renamed argument", "Up to {max} characters", "Hasta {maximo} caracteres"],
    ["a dropped argument", "Up to {max} characters", "Hasta 255 caracteres"],
    ["an argument of another kind", "{max, number} characters", "{max} caracteres"],
    [
      "a select with another branch set",
      "{role, select, admin {Administrator} other {Member}}",
      "{role, select, owner {Propietario} other {Miembro}}",
    ],
    [
      "an argument only one plural branch takes",
      "{n, plural, one {# of {total}} other {#}}",
      "{n, plural, one {#} other {#}}",
    ],
  ])("tells apart %s", (_case, source, translated) => {
    expect(same(source, translated)).toBe(false);
  });

  it("leaves the plural categories to the language", () => {
    expect(
      same(
        "{n, plural, one {# bank} other {# banks}}",
        "{n, plural, one {# banco} many {# de bancos} other {# bancos}}",
      ),
    ).toBe(true);
  });

  it.each([
    ["a tag", "Read the <b>terms</b>"],
    ["an unclosed argument", "Up to {max characters"],
    ["a plural with no other", "{n, plural, one {# bank}}"],
  ])("refuses %s", (_case, message) => {
    expect(icuSignature(message).refusal).not.toBeNull();
  });
});
