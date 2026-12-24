# Catalogues and their gates

ICU MessageFormat on both sides: one placeholder syntax for whoever translates and for the gates.

## Where catalogues live

| Side | Path | Keyed by | English lives |
|---|---|---|---|
| PWA | `pwa/messages/<locale>/<namespace>.json`, namespace = surface (`auth`, `shell`, `banks`, …) | hierarchical key | `en` catalogue (source of the key set) |
| API problems | `api/translations/problems+intl-icu.es.yaml` | `ProblemDetails.type` | the literal in code |
| API validation | `api/translations/validators+intl-icu.es.yaml` (built-ins: the Spanish catalogue `symfony/validator` ships) | the English message | the literal in code |
| API mail | `api/translations/mail+intl-icu.<locale>.yaml` | hierarchical key | `en` catalogue |

One PWA file per namespace so parallel bulk stories do not conflict. English API titles and messages stay in code so
the log line and the Behat assertions keep reading them and no English sentence is stated twice. `symfony/translation`
moves to `require` and the translator is on in every environment; `config/packages/translation.yaml` loses its reason.

## PWA gates (`make pwa.quality` and its dry-run)

**`tests/i18n-catalogue-parity.test.ts`** — universe from the files on disk and the `Locale` allowlist, never a list.

- every locale holds every namespace file;
- identical key sets;
- identical ICU argument names and plural/select branches per key;
- no empty value;
- every key is referenced from `pwa/src` (an unused key fails);
- every referenced key exists (`tsc` through typed messages; an AST walk for namespaces);
- a dynamic key is legal only as a template over a union type whose members the gate enumerates; any other computed
  key fails closed.

**`tests/ui-copy-language.test.ts`** — replaced in i18n-1, detector kept, two subjects: no Spanish literal in
`pwa/src`, and no Spanish-reading value in an `en` catalogue.

**`tests/hardcoded-copy.test.ts`** — counts rendered literals (JSX text, copy attributes) in `pwa/src` against a
ceiling that only moves down. i18n-12 sets it to zero and turns it into an absolute rule. Dev-only surfaces are out of
its universe by the `lang="en"` root they must declare, which the gate asserts.

**`tests/backoffice-route-titles.test.ts`** — same three claims; a route declares `generateMetadata` resolving a
catalogue key, and the gate resolves it in every locale and asserts distinctness per locale.

**Formatting** — no `Intl.*` or `toLocale*` outside the date-time provider and the number formatter.

**Layering** — a dependency-cruiser rule: nothing under `context/**/domain` or `application` reaches `next-intl`.

Tests mount the real `en` catalogue through one shared wrapper, so copy assertions keep proving copy; e2e pins the
cookie to `en` and adds a Spanish smoke spec.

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
