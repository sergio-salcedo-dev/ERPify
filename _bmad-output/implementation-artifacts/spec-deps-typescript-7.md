---
title: 'TypeScript 7 checks the types, TypeScript 6 serves the tools'
type: 'chore'
created: '2026-12-30'
status: 'in-review'
---

# TypeScript 7 checks the types, TypeScript 6 serves the tools

## Intent

Answer the pending new-versions notice: Dependabot #1462, TypeScript 6.0.3 to 7.1.2, which cannot install because
typescript-eslint admits nothing from 6.1. Take the other releases that are past the seven-day cooldown in the same batch.

## Decisions

1. **Both, side by side.** `typescript` is an npm alias of `@typescript/typescript6`, and `@typescript/native` one of
   `typescript` 7. It is the layout Microsoft gives for this case, and typescript-eslint 8.77 names `@typescript/native` as
   an optional peer, so its own experimental use of 7 needs no new name. `tsc`, hence `npm run typecheck`, is 7. ESLint,
   `next build` and the tests that read the syntax tree get 6. No `--legacy-peer-deps`.
2. **Why now and not when typescript-eslint admits 7:** the type check goes from 17.6 s to 2.5 s, measured cold on 4 CPUs,
   three runs each (18.5, 17.6, 16.5 against 2.2, 2.5, 2.7). Discarded: ignoring the major in `.github/dependabot.yaml`. It
   costs nothing and gains nothing, and an `ignore` says nothing when its reason ends.
3. **Two compilers read the same code.** `next build` still checks with 6. They agree on this tree, and a file with a type
   error fails both. The day they disagree, the build is red: a cost, not a hole.
4. **A test says when to undo it.** Dependabot skips an aliased package, so neither copy is watched.
   `typescript-versions.test.ts` fails on the typescript-eslint bump that raises its upper bound, with the steps in its
   message. New releases of the two aliases are read off `npm outdated`, in `/deps-update`.
5. **#1462 is not closed by hand.** Dependabot closes it on its next npm run, once `typescript` is no plain dependency.
6. **Majors stay out:** `sentry/sentry` 5 and `sentry/sentry-symfony` 6 (10 and 18 December) are a migration of their own.

## What moves

| Ecosystem | Versions |
|---|---|
| npm, runtime | `next` 16.5.3, `@base-ui/react` 1.10.0, `@hookform/resolvers` 7.0.26, `@sentry/nextjs` 11.29.0, `lucide-react` 1.96.0, `react-hook-form` 7.94.0, `postcss` 8.5.35, `autoprefixer` 10.7.1 |
| npm, development | `eslint` 10.17.0, `@next/eslint-plugin-next` 16.5.3, `@vitejs/plugin-react` 6.4.0, `dependency-cruiser` 18.9.1, TypeScript as above |
| Composer | `sentry/sentry` 4.40.0, `sentry/sentry-symfony` 5.18.0, `guzzlehttp/psr7` 3.7.0, `phpunit/phpunit` 13.5.5 |

Every npm version resolved was published before 2026-12-23T09:00Z (`--before`). Left inside the cooldown: typescript-eslint
8.78 and 8.79, `@sentry/nextjs` 11.30, `@formatjs/icu-messageformat-parser` 3.5.24, `phpunit` 13.5.6 and 13.5.7, `psr7` 3.8.0,
`rector` 2.9.8, `phpdocumentor/type-resolver` 2.1.1.

Work the bumps asked for: ESLint 10.17 types the answer of `calculateConfigForFile` as possibly `undefined`, so
`jsxA11yRuleSetGate.test.ts` says so; `api/config/reference.php` regenerated for the Sentry bundle; the version gate of
`docs/project-context.md` reads an npm alias as its constraint.

## Acceptance criteria and their tests

| Criterion | Test |
|---|---|
| `tsc` is 7 and what tools import is 6 | `typescript-versions.test.ts` |
| Something tells us when 6 can go | the same, third case |
| `next build` still refuses a type error | by hand: a planted one fails it |
| The page of versions stays true over an alias | `ProjectContextManifestRulesGateTest`, `ProjectContextVersionGateTest` |

## Verification

| Check | Exit |
|---|---|
| `npm ci`, clean tree | 0 |
| `npm run typecheck` (7), `tsc6 --noEmit` (6) | 0 each |
| `lint`, `lint:graph`, `format`, `contract:check` | 0 each |
| `npx vitest run` (4 473 passed, 1 skipped) | 0 |
| `next build`; with a planted type error | 0; 1 |
| `docker build --target prod` of `pwa/`, then `GET /login` in it | 0; 200 |
| `make php.unit` (9 544 tests, 21 skipped) | 0 |
| `make php.behat` (799 scenarios) | 0 |
| `make php.lint.config-reference`, on the commit | 0 |
| `make -k php.quality.dry-run` | 2: `composer.check.missing-deps`, which needs `apcu`, absent in this image, and `php.lint.config-reference`, which reads the commit and ran before it |

`php.unit`, `php.behat` and the quality sweep ran before the last merge of `main`; after it, PHPStan, PHP CS, the 2 382 gate, Sentry and monitoring tests and every PWA check were run again: 0 each.

## Where the review layers ran

Pending: Blind Hunter, Edge Case Hunter, Acceptance Auditor.
