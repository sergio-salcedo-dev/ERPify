---
title: Convergence phase 0 — a generated API contract the PWA compiles against
status: done
---

# Convergence phase 0: API contract

## Intent

Phase 0 of `docs/erpifai-convergence-roadmap.md`: the API publishes an OpenAPI document derived from the
code the router and the serializer run, the PWA's transport types are generated from it, and CI fails
when either side drifts. No persistence change, so the phase has no owner gate.

## What was measured first

- The API published no OpenAPI document and carried no bundle that could.
- The PWA already held paths and verbs to the router (`pwa/tests/api-endpoint-contract.test.ts`). Bodies
  were held to nothing: each adapter declared its wire interface and guard by hand.
- Drift found: no member name and no path had drifted. The bank adapter had drifted in looseness — it
  documented `logoImageId` as "optional on the wire" (the API always sends it on a read view) and its
  write guard read an `accountCount` the create and update views never carry. The mocked Playwright
  fixtures (`pwa/tests/e2e/fixtures/banks-api.ts`) send both shapes, so the reader's tolerance is kept and
  the claim is corrected.
- Found by the conformance test added in review: `ChangeUserRolesRequest.roles` was documented optional
  while `Count(min: 1)` refuses its empty default. The requiredness rule now asks the validator.

## Decision

`docs/adr/api-contract-openapi.md`. A repository-owned generator writes a committed `api/openapi.json`;
what it cannot derive is listed in a registry whose size is pinned; a dependency-free emitter writes the
PWA's types from the document. The alternatives, and the cost of owning both tools, are argued there. The
choice to keep the repository-owned generator and emitter after review was taken by the director under
the owner's delegation on 2026-12-24.

## Acceptance criteria

1. `api/openapi.json` is generated from the prod router and the DTOs, and a gate fails when it is stale.
2. Every production route is an operation of the document and every operation is a production route,
   verb for verb.
3. No schema is written by hand except the three shapes no DTO carries, and those are checked against the
   code that emits them.
4. An operation facet that cannot be derived is listed with a reason; the list cannot change unnoticed.
5. A schema is held to what the serializer writes, what the denormalizer accepts and what the validator
   demands.
6. The PWA's transport types are generated from the document, and a gate fails when they are stale.
7. A renamed or removed API member is a `tsc` error in a migrated adapter.
8. Every PWA endpoint constant resolves to an operation of the document.
9. Both gates run in CI.
10. The generator refuses rather than approximates, and each refusal has a standing test.

## AC → test matrix

| AC | Held by |
| -- | ------- |
| 1 | `make php.lint.openapi` (in `php.quality` and `php.quality.dry-run`) |
| 2 | `OpenApiContractGateTest::theDocumentAndTheRouteManifestListTheSameOperations` |
| 3 | `DocumentedOperationConformanceTest` (envelopes through the real responders; live operations; a 422 with `violations`), `DocumentedSchemaConformanceTest::thePaginationSchema…`, `::theProblemSchema…` |
| 4 | `OpenApiGeneratorTest::theGeneratorStopsWhenTheCodeAndTheRegistryDisagree`, `OpenApiContractGateTest::anOperationIsMarkedUntyped…`, `::theSizeOfTheUntypedRegistryIsADecisionSomebodyReads` |
| 5 | `DocumentedSchemaConformanceTest`: every response schema, every request schema, the required-only payload, every query string, the fixture shapes |
| 6 | `make pwa.contract.dry-run`; `generate-api-contract.test.ts` "is what the emitter produces", the command-line cases |
| 7 | `tsc` over `ApiBankRepository.ts` and `bankApiContract.test.ts` |
| 8 | `api-endpoint-contract.test.ts` (constants → manifest) + `generate-api-contract.test.ts` "lists exactly the operations of the route manifest" |
| 9 | `.github/workflows/ci.yml` runs `php.quality.dry-run` and `pwa.quality.dry-run`, unchanged |
| 10 | `OpenApiOperationReaderTest` (underivable answers), `OpenApiSchemaFactoryTest` (refused members), `OpenApiGeneratorTest` (router dump, registry lines), `OpenApiSamplesTest` (the builders the conformance tests stand on) |

## Migrated, and not

- **Typed in the document:** see `api/.openapi-untyped-operations` for what is not; every other operation
  is typed in full.
- **PWA:** the four typed bank operations (search, get, create, update) in `ApiBankRepository`.
  `ApiBankCountReader` and the logo write stay hand-typed: their operations are registered untyped.
- **Not migrated:** bank accounts, users, audit, identity, sessions, documents, health.

## Falsification (each planted, seen red, removed)

| Plant | Red |
| ----- | --- |
| `BankDetailResource::$shortName` renamed | `php.lint.openapi` exit 2; after regenerating, `pwa.contract.dry-run` exit 2 and `tsc` TS2345 in `ApiBankRepository.ts` |
| `occurredAt` renamed inside the `array{…}` shape of `DocumentCustodyPageResource` | `php.lint.openapi` exit 2 |
| a new `POST` action returning `JsonResponse` | `php.lint.openapi` exit 2, naming both underivable facets and the line to register |
| `api/openapi.json` hand-edited (`shortName` → `shortNombre`) | `php.lint.openapi` exit 2; `DocumentedSchemaConformanceTest` and `DocumentedOperationConformanceTest` red |
| `#[SerializedName('accounts')]` on a resource property | `php.lint.openapi` green (the generator cannot see it); `DocumentedSchemaConformanceTest` red |
| a registry line deleted / a line for a derivable facet | `php.lint.openapi` exit 2; `OpenApiContractGateTest` red |
| the generated TypeScript hand-edited | `pwa.contract.dry-run` exit 2; `generate-api-contract.test.ts` red; `tsc` red in `bankApiContract.test.ts` |
| `API_ENDPOINTS.BACKOFFICE.BANKS.LIST` path renamed | `api-endpoint-contract.test.ts` red |
| `--chekc` passed to the emitter | exit 2, nothing written |

## Residuals

- The untyped facets, each with its reason, in `api/.openapi-untyped-operations`.
- The generator's blind spots, in `api/tools/openapi/dump.sh` and the ADR's gate table.
- The PWA adapters not yet migrated. Roadmap finding 4 stays open for them.
- The mocked Playwright bank fixtures send shapes the API does not (`accountCount` on a write, no
  `logoImageId` on a read). They are not typed from the contract.
- The generator and the emitter are code this repository maintains; the ADR states the size and what a
  `symfony/type-info` or `nikic/php-parser` major would break.

## Where the review layers ran

All three layers ran on `9c14cfe5` on 2026-12-24 as parallel read-only subagents — Blind Hunter, Edge Case
Hunter, Acceptance Auditor — on pull request #1412, which carried no review thread. No GRAVE. Every patch
was applied on the same branch, in the commits after `9c14cfe5`.

| Finding | Outcome |
| ------- | ------- |
| A1 array shapes emitted as open maps | applied: `ArrayShapeType` arm; the custody entries are typed |
| A2 `$ref` + `enum` dropped the enum in the emitter | applied: a closed set wins beside anything |
| A3 bare object emitted `Record<string, never>` | applied: open unless `additionalProperties: false` |
| A4 bare `array` admitted against the docblock | applied: refused on a response, stated as array-or-object on a payload |
| A5 `Length(min:)` stricter than validation | not applied as stated: Symfony 8.2's `LengthValidator` skips only `null`, so `""` is refused and `minLength` is true. Requiredness now asks the validator, and two bounds on one member state the narrower |
| B1 a helper's parameter typed from another method | applied: a variable means what its own method assigned |
| B2 partial derivation silent | applied: every `return` must be a recognised answer; no typed operation moved to the registry |
| B3 `$meta` on `respondCollection()` ignored | applied: refused |
| B4 a body under 204 | applied: refused |
| B5 `self::X` statuses; crashes instead of refusals | applied |
| B6 routes with several methods | applied: refused in `RouterDump` |
| B7 a DTO named like a shared schema | applied: refused |
| B8 Uid value objects | applied: `AbstractUid` is a string; an abstract class is refused |
| B9 `Choice` on nullable, `match: false`, defaults, nested DTOs | applied; a nested payload DTO without `#[Assert\Valid]` is refused |
| B10 empty string-keyed map | applied: refused on a response unless an `ArrayObject` |
| C1 no standing test of the refusals | applied: `OpenApiGeneratorTest`, `OpenApiSamplesTest` |
| C2 envelope and operations untested | applied: `DocumentedOperationConformanceTest` |
| C3 query DTOs and required-only payloads | applied; found `ChangeUserRolesRequest.roles` |
| C4 `violations` | applied: `ProblemViolation`; the problem stays open, as the error contract allows extensions |
| C5 the ceiling worded as a ratchet | applied: one equality, worded as a tripwire |
| C6 emitter robustness | applied |
| C7 type-level pin in the PWA | applied: `bankApiContract.test.ts`; request bodies are object literals |
| C8 `dump.sh` swallowing a router failure | applied |
| C9 placement | applied: the functional tests moved to `tests/Functional/Gate/`; the engine unit tests stay `home` |
| D1–D7 the record | applied |
