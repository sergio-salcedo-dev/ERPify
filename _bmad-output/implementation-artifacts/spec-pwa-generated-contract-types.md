---
title: Every PWA adapter types its wire shapes from the generated API contract
status: in-review
branch: refactor/pwa-generated-contract-types-vg0b
---

# Quick spec — PWA adapters on the generated contract

## Intent

A member the API renames, retypes or drops stops the PWA compiling, whichever adapter reads it. Before this, only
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

Taken by the implementing agent within its brief; 1, 3 and 6 follow what the brief asked for.

1. **Three DTOs for six untyped answers, wire unchanged:** `BankCountResource`, `HeldImageResource` (shared by the
   logo and the avatar), `HealthResource` (shared by the three probes).
2. **`BareResourceResponder` for the answers with no envelope.** Discarded: wrapping them in `data` (a wire change),
   and a flag on `ResourceResponder` (it would put the exception one argument away from every endpoint).
3. **A gate that is a mechanism:** `wire-type-ownership.test.ts` reads each `HttpClient` call through the type
   checker. Discarded: a dependency-cruiser rule that the adapter imports the generated module (importing it once
   and restating the next shape passes), and typing the port by operation (generated infrastructure in `domain/`).
4. **`Tolerant<Row, Absent>` is shared**, extracted from the bank adapter once five adapters needed it.
5. **The proof `code` has its own pin.** It is optional on every re-proving route, so a body that lost it would
   still accept the shared proof body and the second factor would never arrive.
6. **The sign-in request stays hand-typed**: the firewall consumes it, so there is no DTO to derive from.

## Acceptance criteria and their tests

| AC | Test |
| --- | --- |
| Every JSON body an adapter sends or reads is typed by its operation | `wire-type-ownership.test.ts` "holds for every call…"; floor on operations and verbs |
| The gate refuses a restated answer, an inline body, a foreign member, `any`, an unknown path | same file, one probe per case |
| The six answers are typed and keep their bytes | `BareResourceResponderTest`, `BankCountControllerTest`, the three health controller tests, `count.feature`, `logo.feature`, `avatar.feature`, `health/*.feature` |
| The document states what they answer | `DocumentedOperationConformanceTest` (bare responder; bank total and probes driven live) |
| The generator reads a bare answer and adds no envelope | `OpenApiOperationReaderTest`, `OpenApiGeneratorTest` |
| 12 facets stay untyped, down from 18 | `OpenApiContractGateTest` |
| A status write offers exactly what the API accepts | `passwordProofContract.test.ts` |
| Every re-proving route names `code` | `passwordProofContract.test.ts`; `PasswordProofWire.test.ts` for the value |
| A bank write reads 0 accounts whatever its body carries | `ApiBankRepository.test.ts` |
| Guards admit and refuse what they did before, bar the row above | the adapters' existing suites, unchanged |

## Residuals

Blind spots of the gate: its header and `docs/adr/api-contract-openapi.md` (D7, gates table). None is a security,
GDPR or audit residual.

## Verification

| Check | Result |
| --- | --- |
| `make -k php.quality.dry-run`, final tree (includes `php.stan`, `php.deptrac`, `php.lint.openapi`) | exit 2; the single red is `composer.check.missing-deps`, which cannot run in this container (no `apcu`). CI is the arbiter |
| `make -k php.quality` | exit 2; that same red plus one line-length warning in a test docblock, rewrapped before the run above |
| `make php.unit` | exit 0; 7629 tests, 19 skipped |
| `make php.behat` | exit 0; 765 scenarios |
| `npx vitest run` | exit 0; 4061 passed, 1 skipped |
| `lint`, `lint:graph`, `typecheck`, `format`, `make pwa.contract.dry-run` | exit 0 each |
| Playwright e2e | not run locally; left to CI |

## Where the review layers ran

Pending: Blind Hunter, Edge Case Hunter and Acceptance Auditor have not run.
