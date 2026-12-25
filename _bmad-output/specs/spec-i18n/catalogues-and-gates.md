# Catalogues and their gates

ICU MessageFormat on both sides, except the validation messages: those keep the validator's own `{{ limit }}` and `|`,
because their key is the constraint's English sentence and the validator's Spanish is written that way.

## Where catalogues live

| Side | Path | Keyed by | English lives |
|---|---|---|---|
| PWA | `pwa/messages/<locale>/<namespace>.json`, namespace = surface (`auth`, `shell`, `banks`, …) | hierarchical key | `en` catalogue (source of the key set) |
| API problems | `api/translations/problems+intl-icu.es.yaml` | `ProblemDetails.type` | the literal in code |
| API validation | `api/translations/validators.es.yaml`, read after the Spanish `symfony/validator` ships and rewording some of it | the English message | the literal in code |
| API mail | `api/translations/mail+intl-icu.<locale>.yaml` | hierarchical key | `en` catalogue |

One PWA file per namespace so parallel bulk stories do not conflict. English API titles and messages stay in code so
the log line and the Behat assertions keep reading them and no English sentence is stated twice. `symfony/translation`
moves to `require` and the translator is on in every environment; `config/packages/translation.yaml` loses its reason.

## PWA gates (Vitest, `make pwa.test.unit`; layering in `make pwa.quality`)

**`tests/i18n-catalogue-parity.test.ts`** — universe from the files on disk and the `Locale` allowlist, never a list.

- every locale holds every namespace file;
- identical key sets;
- identical ICU arguments per key: names, kinds, number style and `select` branches. Plural categories belong to the
  language, so only the argument and `other` are required;
- no `date` or `time` argument (a date is formatted through `useDateTimeProvider()` and passed as a string) and no tag;
- no empty value, and no key spelled with a dot;
- no message that is the English one left in place, outside a list of those that read the same;
- every key is referenced from `pwa/src` (an unused key fails);
- `useSurfaceTranslations` is followed like the library's two factories, and its file is the only one that may import
  `createTranslator`;
- every referenced key exists (`tsc` through typed messages; an AST walk for namespaces);
- every call passes exactly the arguments its message takes, as one object literal;
- one usage shape is followed and everything else fails closed: **no dynamic key of any kind**, no spread or computed
  argument, no translator or factory handed on, aliased or re-exported, no dynamic import of the library, no `t.rich` /
  `t.markup` / `t.raw`. The story that first needs a dynamic key admits it as a template over a union the gate
  enumerates.

**`tests/server-only-namespaces.test.ts`** — a hook asks only for a namespace the root layout hands to the browser;
`about`, `flow` and `roadmap` are withheld and read by Server Components.

**`tests/ui-copy-language.test.ts`** — replaced in i18n-1, detector kept, two subjects: no Spanish literal in
`pwa/src`, and no Spanish-reading value in an `en` catalogue.

**`tests/hardcoded-copy.test.ts`** — refuses every rendered literal (JSX text, copy attributes) in `pwa/src`,
naming the file and the text. Dev-only surfaces are outside it, found by the `isDevToolsAvailable()` check that
hides them, and the gate requires their `lang="en"`; so are the data it lists, one text of one file at a time and
wherever that file shows it, where an entry its file no longer shows is refused.

**`tests/backoffice-route-titles.test.ts`** — same three claims; a route declares `generateMetadata` resolving a
catalogue key, and the gate resolves it in every locale and asserts distinctness per locale.

**`tests/locale-formatting-boundary.test.ts`** — no `Intl`, `toLocale*`, `localeCompare`, `toFixed`, `date-fns` or
written-out region outside the date-time provider, the number formatter and the region map; the language-blind
`dateTimeProvider` instance never writes a date a person reads; a bare `lang` literal never wraps a component of the
project, nor anything it cannot see to be words (`<SurfaceLanguage>` does, and the formatters read it), and the file that declares a language asks for no
formatter.

**Layering** — a dependency-cruiser rule: nothing under `context/**/domain` or `application` reaches `next-intl`.

Tests mount the real `en` catalogue through one shared wrapper, so copy assertions keep proving copy; e2e pins the
browser's locale to `en` (not the cookie, so negotiation itself stays under test) and adds a Spanish smoke spec.

## API gates (`make php.lint.translation-coverage`, in `php.quality` and its dry-run)

Kernel-free tests under `api/tests/Unit/Gate/`, classified in `api/.artifact-gate-placement`.

- every `type` the tree can mint (`DomainException` subclasses by reflection; `ProblemDetailsFactory` defaults as
  quoted literals) has an `es` title, and no `es` entry lacks a type;
- every custom constraint message under `src` has an `es` entry, and the reverse;
- every mail key exists in both locales with equal ICU arguments;
- `ConstraintMessageValueGateTest` extended: a translation may not introduce a value placeholder its English lacks.

## What a green does not prove

That a translation is correct, natural or consistent with the glossary; that a string built by concatenation is
translated; that copy arriving from the API matches the page's language when a client sends another header. Review
owns those.
