import { readFileSync } from "node:fs";
import {
  parse,
  TYPE,
  type MessageFormatElement,
  type NumberElement,
} from "@formatjs/icu-messageformat-parser";
import ts from "typescript";
import { describe, expect, it } from "vitest";
import { SUPPORTED_LOCALES, Locale } from "@/context/shared/i18n/domain/Locale";
import { CATALOGUES } from "@/context/shared/i18n/infrastructure/catalogues";
import {
  entriesOf,
  flatCatalogueOf,
  flatten,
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
 * sets are identical and none is spelled with a dot; every value is a non-empty string; and each message
 * takes the same ICU arguments in every locale — same names, same kinds, same number style, same `select`
 * branches. No other locale answers a key with the English text, except the ones {@link SAME_IN_EVERY_LOCALE}
 * lists, and a listed key that stops being the same is refused. Plural *categories* are deliberately not compared, because they belong to the language (English
 * has `one`/`other`, other languages more): the argument and `other` are required, the rest is the
 * translator's. A message holding a tag is refused outright, since no catalogue value is rendered as markup,
 * and so is a `date` or `time` argument: a date reaches the page through `dateTimeProvider`, and the
 * library's own formatting would use whatever time zone the rendering side happens to run in.
 *
 * **Usage** ({@link translationUsage}). Every key is asked for somewhere in `src/`, and every key asked
 * for exists, with exactly the arguments its message takes ({@link argumentProblems}): one left out makes the
 * library render the key's path, and one misspelled is that plus a value nobody reads. The walk reads the
 * TypeScript AST and follows exactly one shape — a translator bound to a name by `useTranslations(…)` /
 * `getTranslations(…)` / `useSurfaceTranslations(…)` and called with a literal key and, where the message
 * takes any, an object literal
 * naming each argument. Everything it cannot follow fails closed rather than being skipped: a computed key
 * or namespace; arguments held in a variable, spread or computed; a translator handed to another function; a
 * second namespace under one name; `t.rich` / `t.markup` / `t.raw`; a factory mentioned anywhere but as the
 * thing being called; and any road into the library, or into the module of `useSurfaceTranslations`, outside
 * {@link FOLLOWED_IMPORTS} — another name, a re-export, a dynamic `import()`, a `require`. The library's
 * `createTranslator` answers without a provider and in any language, so exactly one file may import it:
 * {@link SURFACE_FACTORY_FILE}, which hands its translators out only through that hook.
 *
 * **What a green does not prove.** That a translation is correct, natural or consistent; that a key is
 * asked for on a path anyone reaches; that an argument is given a value of the right kind, or the right
 * value (names are compared, values are not read); that a translator listed among the dependencies of a call
 * named like a hook is only a dependency there; that `import(variable)` does not name the library, since
 * only a literal specifier is read; that no copy is written as a literal (the hardcoded-copy gate
 * refuses those); or that two plural forms say the same thing. A dynamic key is not supported at all
 * yet — the day a surface needs one, it is admitted here as a template over a union this gate enumerates,
 * not by loosening the rule.
 */
const SOURCE_EXTENSIONS = new Set([".ts", ".tsx"]);
/** The walk must be reading the application, not a narrowed corner of it. */
const SOURCE_FILE_FLOOR = 500;

const LIBRARY = /^(?:next-intl|use-intl)(?:\/|$)/;
/** The one module of our own that hands out translators, however it is spelled in an import. */
const SURFACE_FACTORY = "useSurfaceTranslations";
const SURFACE_FACTORY_MODULE = /(?:^|\/)useSurfaceTranslations(?:\.ts)?$/;
const SURFACE_FACTORY_FILE = "src/context/shared/i18n/infrastructure/ui/useSurfaceTranslations.ts";
const TRANSLATOR_FACTORIES = new Set(["useTranslations", "getTranslations", SURFACE_FACTORY]);
/** What `src/` may import from the library. Anything else reaches messages by a road this gate cannot see. */
const FOLLOWED_IMPORTS: ReadonlyMap<string, ReadonlySet<string>> = new Map([
  ["next-intl", new Set(["useTranslations", "useLocale", "NextIntlClientProvider"])],
  ["next-intl/server", new Set(["getTranslations", "getLocale", "getRequestConfig"])],
]);
/** Whether a specifier names a module translators come from: the library, or the surface's own factory. */
const givesTranslators = (specifier: string): boolean =>
  LIBRARY.test(specifier) || SURFACE_FACTORY_MODULE.test(specifier);

/** What one file may import from such a module; `undefined` for an entry of the library nobody uses. */
function followedFrom(specifier: string, file: string): ReadonlySet<string> | undefined {
  if (SURFACE_FACTORY_MODULE.test(specifier)) return new Set([SURFACE_FACTORY]);
  const followed = FOLLOWED_IMPORTS.get(specifier);
  return specifier === "next-intl" && file === SURFACE_FACTORY_FILE
    ? new Set([...(followed ?? []), "createTranslator"])
    : followed;
}
/** Translator members that take a key the way a call does. */
const KEY_METHODS = new Set(["has"]);

interface TranslationCall {
  at: string;
  key: string;
  /** The ICU arguments the call names. */
  passes: string[];
}

interface Usage {
  /** Every key asked for, by a call or by `has`. */
  keys: string[];
  /** The calls that render a message, with what each hands it. */
  calls: TranslationCall[];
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

/** The argument names an object literal states, or `null` when they cannot all be read off the source. */
function argumentNames(values: ts.Expression | undefined): string[] | null {
  if (values === undefined) return [];
  if (!ts.isObjectLiteralExpression(values)) return null;
  const names: string[] = [];
  for (const property of values.properties) {
    if (!ts.isPropertyAssignment(property) && !ts.isShorthandPropertyAssignment(property)) {
      return null;
    }
    if (!ts.isIdentifier(property.name) && !ts.isStringLiteral(property.name)) return null;
    names.push(property.name.text);
  }
  return names;
}

/** Whether an identifier is the name of a member, a prop or a type that merely shares its spelling. */
function isMemberName(node: ts.Identifier): boolean {
  const parent = node.parent;
  return (
    (ts.isPropertyAccessExpression(parent) && parent.name === node) ||
    (ts.isPropertyAssignment(parent) && parent.name === node) ||
    ts.isJsxAttribute(parent) ||
    ts.isTypeReferenceNode(parent)
  );
}

/**
 * The library specifier a node reaches by a road other than an import declaration: a re-export, a dynamic
 * `import()`, a `require` in either spelling. `null` when it reaches none.
 */
function otherRoadIntoLibrary(node: ts.Node): string | null {
  let specifier: ts.Node | undefined;
  if (ts.isExportDeclaration(node) && !node.isTypeOnly) {
    specifier = node.moduleSpecifier;
  } else if (ts.isExternalModuleReference(node)) {
    specifier = node.expression;
  } else if (
    ts.isCallExpression(node) &&
    (node.expression.kind === ts.SyntaxKind.ImportKeyword ||
      (ts.isIdentifier(node.expression) && node.expression.text === "require"))
  ) {
    specifier = node.arguments[0];
  }
  const text = literalText(specifier);
  return text !== null && givesTranslators(text) ? text : null;
}

/**
 * The catalogue keys one source file asks for, and everything in it this walk refuses to guess about.
 */
export function translationUsage(file: string, text: string): Usage {
  const source = ts.createSourceFile(file, text, ts.ScriptTarget.Latest, true);
  const usage: Usage = { keys: [], calls: [], findings: [] };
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
    if (!givesTranslators(specifier) || clause === undefined || clause.isTypeOnly) continue;
    const followed = followedFrom(specifier, file);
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
    // An import binds the factory's name and is judged above; everywhere else the name may only be called.
    if (ts.isImportDeclaration(node)) return;
    const road = otherRoadIntoLibrary(node);
    if (road !== null) refuse(node, `reaches "${road}" other than by an import declaration`);
    if (
      ts.isIdentifier(node) &&
      factories.has(node.text) &&
      !isMemberName(node) &&
      !(ts.isCallExpression(node.parent) && node.parent.expression === node)
    ) {
      refuse(
        node,
        `mentions ${node.text} without calling it; an alias is a translator nobody follows`,
      );
    }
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

  const record = (name: string, call: ts.CallExpression, renders: boolean): void => {
    const key = literalText(call.arguments[0]);
    if (key === null) {
      refuse(call, "asks for a key that is not a literal");
      return;
    }
    const [, values, ...formats] = call.arguments;
    const passes = argumentNames(values);
    if (renders && (passes === null || formats.length > 0)) {
      refuse(call, "passes arguments that are not one object literal naming each of them");
    }
    for (const namespace of namespaces.get(name) ?? []) {
      const full = namespace === "" ? key : `${namespace}.${key}`;
      usage.keys.push(full);
      if (renders && passes !== null) usage.calls.push({ at: at(call), key: full, passes });
    }
  };

  /**
   * A hook's dependency array names the translator without doing anything with it. It is told from an array the
   * hook would keep (`useState([t])`) by its place: the last argument, straight after the function it guards.
   */
  const isHookDependency = (node: ts.Identifier): boolean => {
    const array = node.parent;
    const call = array.parent;
    if (
      !ts.isArrayLiteralExpression(array) ||
      !ts.isCallExpression(call) ||
      !ts.isIdentifier(call.expression) ||
      !/^use[A-Z]/.test(call.expression.text) ||
      call.arguments.at(-1) !== array
    ) {
      return false;
    }
    const guarded = call.arguments.at(-2);
    return (
      guarded !== undefined && (ts.isArrowFunction(guarded) || ts.isFunctionExpression(guarded))
    );
  };

  // Second pass: every mention of a translator's name is a call with a literal key, or it is refused.
  const follow = (node: ts.Node): void => {
    if (ts.isIdentifier(node) && namespaces.has(node.text) && !declarations.has(node)) {
      const parent = node.parent;
      if (isMemberName(node) || isHookDependency(node)) {
        // Not the translator: a member that merely shares its name, or a dependency list.
      } else if (ts.isCallExpression(parent) && parent.expression === node) {
        record(node.text, parent, true);
      } else if (ts.isPropertyAccessExpression(parent) && parent.expression === node) {
        const call = parent.parent;
        if (
          KEY_METHODS.has(parent.name.text) &&
          ts.isCallExpression(call) &&
          call.expression === parent
        ) {
          record(node.text, call, false);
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

export interface IcuReading {
  /** The arguments a message takes, each with its kind, as comparable strings. */
  signature: string[];
  /** The names alone, which is what a call has to hand over. */
  names: string[];
  /** Why the message is refused, if it is. */
  refusal: string | null;
}

export function icuSignature(message: string): IcuReading {
  let elements: MessageFormatElement[];
  try {
    elements = parse(message);
  } catch (error) {
    return {
      signature: [],
      names: [],
      refusal: `is not valid ICU MessageFormat (${(error as Error).message})`,
    };
  }
  const names = new Set<string>();
  const signature = new Set<string>();
  let refusal: string | null = null;
  const walk = (nodes: readonly MessageFormatElement[]): void => {
    for (const node of nodes) {
      if (node.type !== TYPE.literal && node.type !== TYPE.pound && node.type !== TYPE.tag) {
        names.add(node.value);
      }
      switch (node.type) {
        case TYPE.literal:
        case TYPE.pound:
          break;
        case TYPE.tag:
          refusal = `holds the tag <${node.value}>; no catalogue value is rendered as markup`;
          break;
        case TYPE.date:
        case TYPE.time:
          refusal = `formats {${node.value}} as a ${TYPE[node.type]}; pass a string from dateTimeProvider`;
          break;
        case TYPE.number:
          signature.add(`${node.value}: number (${numberStyle(node.style)})`);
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
  return { signature: [...signature].sort(), names: [...names].sort(), refusal };
}

/** A number's style as comparable text: a named one, a skeleton's tokens, or `default` for none. */
function numberStyle(style: NumberElement["style"]): string {
  if (!style) return "default";
  return typeof style === "string" ? style : JSON.stringify(style.tokens);
}

/** What each call hands its message against what the message takes: nothing left out, nothing nobody reads. */
export function argumentProblems(
  calls: readonly TranslationCall[],
  messages: ReadonlyMap<string, string>,
): string[] {
  return calls.flatMap(({ at, key, passes }) => {
    const message = messages.get(key);
    // A key no catalogue holds is the key comparison's finding, not this one's.
    if (message === undefined) return [];
    const takes = icuSignature(message).names;
    const missing = difference(takes, new Set(passes));
    const unread = difference(passes, new Set(takes));
    return [
      ...missing.map((name) => `${at} ${key} takes {${name}}, which the call does not pass`),
      ...unread.map((name) => `${at} ${key} does not take {${name}}, which the call passes`),
    ];
  });
}

const difference = <T>(from: Iterable<T>, minus: ReadonlySet<T>): T[] =>
  [...from].filter((item) => !minus.has(item));

const SOURCE = Locale.EN;
const sourceCatalogue = flatCatalogueOf(SOURCE);
const files = sourceFiles(SRC_ROOT, SOURCE_EXTENSIONS);
const usages = files.map((file) =>
  translationUsage(relativeToPwa(file), readFileSync(file, "utf8")),
);

/** Messages that read the same in every language: an acronym, a code, a cognate, or the name of a class or an ADR. */
const SAME_IN_EVERY_LOCALE = [
  "audit.table.actor",
  "audit.entry.actor",
  "audit.entry.ip",
  "bankAccounts.fields.iban",
  "bankAccounts.fields.bic",
  "bankAccounts.fields.alias",
  "bankAccounts.currency.eur",
  "bankAccounts.chips.alias",
  "errors.notFound.status",
  "errors.accessDenied.status",
  "errors.signInRequired.status",
  "errors.unexpected.status",
  "errors.rateLimited.status",
  "history.diff.no",
  "history.field.iban",
  "history.field.bic",
  "history.field.alias",
  "organization.members.roles",
  "profile.avatar",
  "profile.roles.label",
  "shell.backOffice",
  "shell.goTo.escape",
  "users.role.editor",
  "users.field.roles",
  "users.detail.avatar",
  "roadmap.modules.events.submodules.dispatcher.note",
  "roadmap.modules.events.submodules.replay.note",
  "roadmap.modules.outbox.submodules.writer.note",
  "roadmap.modules.outbox.submodules.deduplication.note",
  "roadmap.modules.outbox.submodules.serialization.note",
  "roadmap.modules.api.submodules.criteria.note",
  "roadmap.modules.api.submodules.sorting.note",
  "roadmap.modules.api.submodules.responses.note",
  "roadmap.modules.api.submodules.dto.note",
  "roadmap.modules.security.submodules.rbac.note",
  "roadmap.modules.authentication.submodules.onboarding.note",
  "roadmap.modules.authentication.submodules.reset.note",
  "roadmap.modules.images.submodules.deletion.note",
  "roadmap.modules.costAllocation.submodules.drivers.note",
  "roadmap.modules.portals.submodules.shell.note",
  "roadmap.modules.commissions.submodules.triggers.note",
  "roadmap.modules.assurance.submodules.gates.note",
];

/** The keys one catalogue answers with the very text of another. */
function sameText(one: ReadonlyMap<string, string>, other: ReadonlyMap<string, string>): string[] {
  return [...one].filter(([key, text]) => other.get(key) === text).map(([key]) => key);
}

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
    const flat = SUPPORTED_LOCALES.map((locale) => [locale, flatCatalogueOf(locale)] as const);
    for (const [key, message] of sourceCatalogue.messages) {
      const expected = icuSignature(message);
      for (const [locale, { messages }] of flat) {
        const translated = messages.get(key);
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

describe("the messages of another locale", () => {
  it("are never the English left in place, but for the ones that read the same in both", () => {
    for (const locale of SUPPORTED_LOCALES.filter((candidate) => candidate !== SOURCE)) {
      const same = sameText(sourceCatalogue.messages, flatCatalogueOf(locale).messages);

      expect({ locale, same: same.sort() }).toEqual({
        locale,
        same: [...SAME_IN_EVERY_LOCALE].sort(),
      });
    }
  });

  it("are compared key by key, so a text two keys share is not one left in place", () => {
    const english = new Map([
      ["a.save", "Save"],
      ["a.alias", "Alias"],
    ]);

    expect(sameText(english, new Map([...english, ["a.save", "Guardar"]]))).toEqual(["a.alias"]);
    expect(sameText(english, new Map([["a.other", "Save"]]))).toEqual([]);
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

describe("the arguments src/ passes", () => {
  it("are read from calls that are really there", () => {
    expect(usages.flatMap((usage) => usage.calls).some(({ passes }) => passes.length > 0)).toBe(
      true,
    );
  });

  it("are exactly the ones each message takes", () => {
    expect(
      argumentProblems(
        usages.flatMap((usage) => usage.calls),
        sourceCatalogue.messages,
      ),
    ).toEqual([]);
  });
});

describe("the usage walk", () => {
  const usageOf = (body: string): Usage =>
    translationUsage(
      "planted.tsx",
      `import { useTranslations } from "next-intl";\nexport function Planted() {\n${body}\n}`,
    );

  it("reads a literal key under its namespace", () => {
    expect(usageOf(`const t = useTranslations("auth"); return t("login.title");`)).toMatchObject({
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

    expect(usage).toMatchObject({ keys: ["auth.a.b", "auth.c"], findings: [] });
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

    expect(usage).toMatchObject({ keys: ["auth.login.title", "auth.login.submit"], findings: [] });
  });

  it("reads the translator of a surface, by either spelling of its module", () => {
    for (const specifier of [
      "@/context/shared/i18n/infrastructure/ui/useSurfaceTranslations",
      "./useSurfaceTranslations",
    ]) {
      const usage = translationUsage(
        "planted.tsx",
        `import { useSurfaceTranslations } from "${specifier}";
         export function Planted() {
           const t = useSurfaceTranslations("components");
           return t("copy.idle");
         }`,
      );

      expect(usage).toMatchObject({ keys: ["components.copy.idle"], findings: [] });
    }
  });

  it.each([
    ["a computed key", `const t = useSurfaceTranslations("components"); return t(key);`],
    ["a computed namespace", `const t = useSurfaceTranslations(area); return t("copy.idle");`],
    ["handing it on", `const t = useSurfaceTranslations("components"); return label(t);`],
    ["an alias of the factory", `const make = useSurfaceTranslations; return make("components");`],
  ])("refuses %s of a surface's translator", (_case, body) => {
    const usage = translationUsage(
      "planted.tsx",
      `import { useSurfaceTranslations } from "./useSurfaceTranslations";
       export function Planted() { ${body} }`,
    );

    expect(usage.findings).not.toEqual([]);
  });

  it("lets the surface's factory alone build a translator outside React", () => {
    const statement = `import { createTranslator } from "next-intl";`;

    expect(translationUsage(SURFACE_FACTORY_FILE, statement).findings).toEqual([]);
    expect(files.map(relativeToPwa)).toContain(SURFACE_FACTORY_FILE);
    expect(translationUsage("src/app/other.ts", statement).findings).not.toEqual([]);
  });

  it("refuses the surface's factory re-exported", () => {
    const statement = `export { useSurfaceTranslations } from "./useSurfaceTranslations";`;

    expect(translationUsage("planted.ts", statement).findings).not.toEqual([]);
  });

  it("lets a hook's dependency list name the translator", () => {
    const usage = usageOf(
      `const t = useTranslations("auth"); useEffect(() => { t("a"); }, [t]); return null;`,
    );

    expect(usage).toMatchObject({ keys: ["auth.a"], findings: [] });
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
    [
      "the translator kept in state through an array",
      `const t = useTranslations("auth"); const [kept] = useState([t]); return kept;`,
    ],
    [
      "the translator handed to a hook ahead of its function",
      `const t = useTranslations("auth"); useThing([t], () => {}, 1); return null;`,
    ],
    [
      "an array of translators a hook takes after a value",
      `const t = useTranslations("auth"); useLabels(ids, [t]); return null;`,
    ],
    [
      "arguments held in a variable",
      `const t = useTranslations("auth"); return t("login.email.tooLong", values);`,
    ],
    [
      "arguments spread from elsewhere",
      `const t = useTranslations("auth"); return t("login.email.tooLong", { max: 1, ...rest });`,
    ],
    [
      "a computed argument name",
      `const t = useTranslations("auth"); return t("login.email.tooLong", { [name]: 1 });`,
    ],
    [
      "formats beside the arguments",
      `const t = useTranslations("auth"); return t("login.email.tooLong", { max: 1 }, formats);`,
    ],
    [
      "a factory under another name",
      `const translator = useTranslations; const t = translator("auth"); return t(key);`,
    ],
    ["a factory handed to a helper", `return labelled(useTranslations);`],
    ["a factory kept in an object", `const kept = { useTranslations }; return kept;`],
    ["a factory called through a member", `return useTranslations.call(null, "auth");`],
  ])("refuses %s", (_case, body) => {
    expect(usageOf(body).findings).not.toEqual([]);
  });

  it.each([
    ["passes nothing", `t("login.email.tooLong")`, ["max"], []],
    ["passes an empty object", `t("login.email.tooLong", {})`, ["max"], []],
    ["misspells the argument", `t("login.email.tooLong", { maximum: 1 })`, ["max"], ["maximum"]],
    ["passes one too many", `t("login.email.tooLong", { max: 1, min })`, [], ["min"]],
    ["passes one to a message that takes none", `t("login.title", { "max": 1 })`, [], ["max"]],
    ["passes exactly what it takes", `t("login.email.tooLong", { max: LIMIT })`, [], []],
  ])("compares the arguments of a call that %s", (_case, call, missing, unread) => {
    const usage = usageOf(`const t = useTranslations("auth"); return ${call};`);
    const problems = argumentProblems(usage.calls, sourceCatalogue.messages).join("\n");

    expect(usage.findings).toEqual([]);
    expect([...problems.matchAll(/ takes \{(\w+)\}/g)].map(([, name]) => name)).toEqual(missing);
    expect([...problems.matchAll(/not take \{(\w+)\}/g)].map(([, name]) => name)).toEqual(unread);
  });

  it("asks nothing of the arguments of `has`, which renders no message", () => {
    const usage = usageOf(
      `const t = useTranslations("auth"); return t.has("login.email.tooLong");`,
    );

    expect(usage.findings).toEqual([]);
    expect(argumentProblems(usage.calls, sourceCatalogue.messages)).toEqual([]);
  });

  it.each([
    ["a named re-export", `export { useTranslations } from "next-intl";`],
    ["a re-export of everything", `export * from "next-intl";`],
    ["a re-export under a namespace", `export * as intl from "use-intl";`],
    ["a dynamic import", `export const load = () => import("next-intl");`],
    ["a require", `const intl = require("next-intl/server");`],
    ["an import by require", `import intl = require("next-intl");`],
    [
      "an import re-exported from this module",
      `import { useTranslations } from "next-intl"; export { useTranslations };`,
    ],
    [
      "an import re-exported as the default",
      `import { useTranslations } from "next-intl"; export default useTranslations;`,
    ],
  ])("refuses %s of the library", (_case, statement) => {
    expect(translationUsage("planted.ts", statement).findings).not.toEqual([]);
  });

  it("leaves another module's re-export, dynamic import and require alone", () => {
    const usage = translationUsage(
      "planted.ts",
      `export * from "./next-intl"; const a = import("./chart"); const b = require("next");`,
    );

    expect(usage.findings).toEqual([]);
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
      calls: [],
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
    ["a number in another style", "{rate, number, percent}", "{rate, number}"],
    [
      "a number under another skeleton",
      "{sum, number, ::currency/EUR}",
      "{sum, number, ::currency/USD}",
    ],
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
    ["a date", "Signed in on {when, date, short}"],
    ["a time inside a plural branch", "{n, plural, other {# at {when, time}}}"],
  ])("refuses %s", (_case, message) => {
    expect(icuSignature(message).refusal).not.toBeNull();
  });

  it("names what to use instead of a formatted date", () => {
    expect(icuSignature("{when, date}").refusal).toContain("dateTimeProvider");
  });
});

describe("the catalogue reading", () => {
  it("reports a key spelled with a dot, which the library would read as nesting", () => {
    const { messages, malformed } = flatten("auth", { login: { "email.label": "Email" } });

    expect(malformed).toEqual(["auth.login.email.label"]);
    expect([...messages.keys()]).toEqual([]);
  });

  it("reports a leaf that is no message, and an empty group", () => {
    expect(flatten("auth", { a: 1, b: {}, c: ["x"] }).malformed).toEqual([
      "auth.a",
      "auth.b",
      "auth.c",
    ]);
  });
});
