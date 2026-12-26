---
title: Every PWA adapter types its wire shapes from the generated API contract
status: done
branch: refactor/pwa-generated-contract-types-vg0b
---

# Quick spec — PWA adapters on the generated contract

## Intent

A member the API renames, retypes, makes nullable or drops stops the PWA compiling, whichever adapter reads it. Before this, only
banks, preferences and the organization reads had that property; every other adapter restated its shapes by hand.

## Inventory: what differed from the contract

Every other operation matched its hand-written type member for member, or was looser only in what its guard
deliberately tolerates (`hasAvatar`, the second-factor flags, `resourceErased`), which `Tolerant` now states.

| Adapter / operation | Difference | Which side was right |
| --- | --- | --- |
| `ApiChangeUserStatusRepository` / `backoffice_user_change_status` | The port took any `UserStatus`; the API accepts `SUSPENDED` and `DEACTIVATED` | The API. The port takes `UserStatusTransition`; the only screen already offered just those two |
| `ApiBankRepository` / create, update | The write guard read an `accountCount` the operation does not state | The API: a write view has no count. The member is no longer read; a write maps to 0 accounts, as it did |
| `ApiUserRepository` / `backoffice_user_search` | The list row named the two second-factor flags, which only the detail states | The API. List and detail have a row type each |
| `ApiBankAccountRepository` / `backoffice_bank_account_search` | The list row named `bankId`, `createdAt`, `updatedAt`, which only the detail states | The API. Same split |
| `ApiDocumentUploader` / `documents_upload_declare` | The id was typed non-null; the API answers `null` for a replayed key whose upload is retired | Both: the adapter sends no key and its guard refuses `null`. The type now shows the narrowing |
| `ApiInviteUserRepository` / `backoffice_invitation_create` | The domain object was posted whole, so any member added to it would reach the wire | The body is now built member by member |
| `ApiLoginRepository` / `identity_login` | The registry's reason omitted the optional `code` | The PWA. `SecondStepLoginGate` reads it; the reason is corrected |

## Decisions

Taken by the implementing agent within its brief; 1, 3 and 7 follow what the brief asked for.

1. **Three DTOs for six untyped answers, wire unchanged:** `BankCountResource`, `HeldImageResource` (shared by the
   logo and the avatar), `HealthResource` (shared by the three probes).
2. **`BareResourceResponder` for the answers with no envelope.** Discarded: wrapping them in `data` (a wire change),
   and a flag on `ResourceResponder` (it would put the exception one argument away from every endpoint).
3. **A gate that is a mechanism:** `wire-type-ownership.test.ts` reads each `HttpClient` call through the type
   checker. Discarded: a dependency-cruiser rule that the adapter imports the generated module (importing it once
   and restating the next shape passes), and typing the port by operation (generated infrastructure in `domain/`).
4. **`Tolerant<Row, Absent>` is shared**, extracted from the bank adapter once five adapters needed it.
5. **A narrowing spells what it expects of the contract** (`Narrowed<Row, Stated, To>`), and the two identity tokens
   are read by functions that take the contract's type. Discarded: a bare intersection, which collapses to `never`
   when the member is retyped and hides a nullable one. The cast from a string to the domain enum stays, inside
   those functions: removing it means deciding what a screen does with a role this build does not know, and today
   the badge renders it as text.
6. **The proof `code` has its own pin.** It is optional on every re-proving route, so a body that lost it would
   still accept the shared proof body and the second factor would never arrive.
7. **The sign-in request stays hand-typed**: the firewall consumes it, so there is no DTO to derive from.

## Acceptance criteria and their tests

| AC | Test |
| --- | --- |
| Every JSON body an adapter sends or reads is typed by its operation | `wire-type-ownership.test.ts` "holds for every call…"; floor on operations and verbs |
| The gate refuses a restated answer, an inline body, a foreign member, `any`, `never`, a type parameter, a mismatched shape, a body nobody reads, an unknown path; and reads a call however it is spelled | same file, one probe per case; each probe the review asked for was seen passing on the former engine |
| A renamed, retyped or newly nullable member an adapter reads stops the build | the mutation experiment below (run by hand, not kept) |
| A register row's second-factor flags are neither judged nor read | `ApiUserRepository.test.ts` |
| The invitation sends only the members the operation takes | `ApiInviteUserRepository.test.ts` |
| The six answers are typed and keep their bytes | `BareResourceResponderTest`, `BankCountControllerTest`, the three health controller tests, `count.feature`, `logo.feature`, `avatar.feature`, `health/*.feature` |
| The document states what they answer | `DocumentedOperationConformanceTest` (bare responder; bank total and probes driven live) |
| The generator reads a bare answer and adds no envelope | `OpenApiOperationReaderTest`, `OpenApiGeneratorTest` |
| 12 facets stay untyped, down from 18 | `OpenApiContractGateTest` |
| A status write offers exactly what the API accepts | `passwordProofContract.test.ts` |
| Every re-proving route names `code` | `passwordProofContract.test.ts`; `PasswordProofWire.test.ts` for the value |
| A bank write reads 0 accounts whatever its body carries | `ApiBankRepository.test.ts` |
| Guards admit and refuse what they did before, bar two: the bank write no longer checks an `accountCount`, the register no longer checks the two second-factor flags | the adapters' existing suites, with those cases adjusted |

## The mutation experiment

Each member of `apiContract.generated.ts` was renamed, retyped and made nullable, one at a time, and the adapters
compiled against each result, then read by the gate: 939 mutants, 675 stopped by `tsc`, 264 silent. None of the
silent ones is a member an adapter reads:

| Silent | Mutants |
| --- | --- |
| Operations no adapter calls (documents list, custody, series, rescan; user unlock) | 171 |
| A request member made nullable, which only widens what the API takes | 40 |
| The problem document of a refusal, which no operation states | 30 |
| Answer members no adapter reads (three of the upload resource, the erasure's answer) | 10 |
| The filter of a query string | 9 |
| Optional request members the PWA never sends (`idempotencyKey`, `sha256`) | 4 |

The gate caught nothing `tsc` missed here, and that is its role: it stops the next hand-written shape, which is
what would take a member out of the reach of `tsc`.

## Residuals

What the gate does not see is in its header and in `docs/adr/api-contract-openapi.md` (D7, gates table): a URL received
as a parameter, casts and guards, bound methods, the raw `fetch` of the dev tools, the problem document, the query
string. None is a security, GDPR or audit residual.

## Verification

Run on the tree with main `34e65941` merged:

| Check | Result |
| --- | --- |
| `make php.rector.dry-run c=--clear-cache` | exit 0 |
| `make -k php.quality.dry-run` (includes `php.stan`, `php.deptrac`, `php.lint.openapi`) | exit 2; the single red is `composer.check.missing-deps`, which cannot run in this container (no `apcu`). CI is the arbiter |
| `make php.unit` (includes `Unit/Gate`) | exit 0; 7640 tests, 19 skipped |
| `make php.behat` | exit 0; 767 scenarios |
| `npx vitest run` | exit 0; 4080 passed, 1 skipped |
| `lint`, `lint:graph`, `typecheck`, `format`, `make pwa.contract.dry-run` | exit 0 each |
| Playwright e2e | not run locally; left to CI |

The first push was red on `php.rector.dry-run`, which had been green locally. Rector caches per file, not per
dependency: the apply run narrowed `BareResourceResponder::respond()` to `JsonResponse` and in the same pass cached
its four callers as clean against the old type, so every later warm dry run exited 0. Replayed: apply, warm dry run
0, dry run with `--clear-cache` 2. CI starts without a cache.

## Where the review layers ran

Blind Hunter, Edge Case Hunter and Acceptance Auditor ran on #1442 at `fe50829b`: no GRAVE, MAJOR findings on the
guarantee and its gate. Every patch was applied; the one argued exception is the cast in decision 5.
