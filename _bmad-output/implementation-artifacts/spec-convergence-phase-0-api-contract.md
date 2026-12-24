---
title: Convergence phase 0 — a generated API contract the PWA compiles against
status: in-review
---

# Convergence phase 0: API contract

## Intent

Phase 0 of `docs/erpifai-convergence-roadmap.md`: the API publishes an OpenAPI document derived from the
code the router and the serializer run, the PWA's transport types are generated from it, and CI fails
when either side drifts. No persistence change, so the phase has no owner gate.

## What was measured first

- 67 production routes (`api/.route-manifest.json`). 28 map a body into one of 26 request DTOs with
  `#[StrictRequestPayload]`; 8 map a query DTO; 28 resource DTOs under `Application/Resource/`.
- The API published no OpenAPI document and carried no bundle that could.
- The PWA already held paths and verbs to the router (`pwa/tests/api-endpoint-contract.test.ts`). Bodies
  were held to nothing: each adapter declared its wire interface and guard by hand.
- Drift found: no member name and no path had drifted. The bank adapter had drifted in looseness — it
  documented `logoImageId` as "optional on the wire" (the API always sends it on a read view) and its
  write guard read an `accountCount` the create and update views never carry. The mocked Playwright
  fixtures (`pwa/tests/e2e/fixtures/banks-api.ts`) send both shapes, so the reader's tolerance is kept and
  the claim is corrected: the adapter is now typed from the API's own shape and states its tolerance as a
  type derived from it.

## Decision

`docs/adr/api-contract-openapi.md`. In short: a repository-owned generator (routes from the prod router,
requests from the mapped DTOs, responses from the action's syntax tree) writes a committed
`api/openapi.json`; what it cannot derive is listed in a registry that only shrinks; a dependency-free
emitter writes the PWA's types from the document. `nelmio/api-doc-bundle`, a hand-written document and
`openapi-typescript` were weighed and discarded there.

## Acceptance criteria

1. `api/openapi.json` is generated from the prod router and the DTOs, and a gate fails when it is stale.
2. Every production route is an operation of the document and every operation is a production route,
   verb for verb.
3. No schema is written by hand except the two shapes no DTO carries, and those are checked against the
   code that emits them.
4. An operation facet that cannot be derived is listed with a reason; the list cannot grow unnoticed or go
   stale.
5. A schema is held to what the serializer actually writes and accepts.
6. The PWA's transport types are generated from the document, and a gate fails when they are stale.
7. A renamed or removed API member is a `tsc` error in a migrated adapter.
8. Every PWA endpoint constant resolves to an operation of the document.
9. Both gates run in CI.

## AC → test matrix

| AC | Held by |
| -- | ------- |
| 1 | `make php.lint.openapi` (in `php.quality` and `php.quality.dry-run`) |
| 2 | `OpenApiContractGateTest::theDocumentAndTheRouteManifestListTheSameOperations` |
| 3 | `DocumentedSchemaConformanceTest::thePaginationSchemaMatches…`, `::theProblemSchemaMatches…` |
| 4 | the generator's refusals (`OpenApiGenerator`), `OpenApiContractGateTest::anOperationIsMarkedUntyped…`, `::theUntypedRegistryOnlyShrinks` |
| 5 | `DocumentedSchemaConformanceTest::everyResponseSchemaMatchesWhatTheSerializerWrites`, `::everyRequestSchemaDescribesAPayloadItsDtoAccepts` |
| 6 | `make pwa.contract.dry-run` (in `pwa.quality` and `pwa.quality.dry-run`); `generate-api-contract.test.ts` "is what the emitter produces" |
| 7 | `tsc` over `ApiBankRepository.ts` (falsified, below) |
| 8 | `api-endpoint-contract.test.ts` (constants → manifest) + `generate-api-contract.test.ts` "lists exactly the operations of the route manifest" |
| 9 | `.github/workflows/ci.yml` runs `php.quality.dry-run` and `pwa.quality.dry-run`, unchanged |

Unit coverage of the engines: `OpenApiSchemaFactoryTest` (10), `OpenApiOperationReaderTest` (20, of which 6
are shapes the reader must decline), the emitter cases in `generate-api-contract.test.ts`.

## Migrated, and not

- **Typed in the document:** 51 of 67 operations in full. 16 carry one or two untyped facets (18 lines in
  `api/.openapi-untyped-operations`).
- **PWA adapters migrated:** the bank context (`ApiBankRepository`; `ApiBankSearchNavigator` through its
  guard). `ApiBankCountReader` reads an untyped operation and stays as it was.
- **Not migrated:** bank accounts, users, audit, identity, sessions, documents, health. Nothing gates
  them; `tests/scripts/generate-api-contract.test.ts` only holds that the generated module is imported
  from `infrastructure/` alone.

## Falsification (each planted, seen red, removed)

| Plant | Red |
| ----- | --- |
| `BankDetailResource::$shortName` renamed | `php.lint.openapi` exit 2; after regenerating, `pwa.contract.dry-run` exit 2 and `tsc` TS2345 in `ApiBankRepository.ts` |
| a new `POST /banks/plant` action returning `JsonResponse` | `php.lint.openapi` exit 2, naming both underivable facets and the line to register |
| `api/openapi.json` hand-edited (`shortName` → `shortNombre`) | `php.lint.openapi` exit 2; `DocumentedSchemaConformanceTest` red |
| `#[SerializedName('accounts')]` on a resource property | `php.lint.openapi` green (the generator cannot see it); `DocumentedSchemaConformanceTest` red |
| a registry line deleted | `php.lint.openapi` exit 2 |
| a registry line for a derivable facet | `php.lint.openapi` exit 2; `OpenApiContractGateTest` red (ceiling and marking) |
| the generated TypeScript hand-edited | `pwa.contract.dry-run` exit 2; `generate-api-contract.test.ts` red |
| `API_ENDPOINTS.BACKOFFICE.BANKS.LIST` path renamed | `api-endpoint-contract.test.ts` red |

## Verification

Recorded in the pull request body with exit codes, from the final tree.

## Residuals

- The 18 untyped facets, each with its reason, in `api/.openapi-untyped-operations`.
- The generator's blind spots, in `api/tools/openapi/dump.sh` and the ADR's gate table.
- The PWA adapters not yet migrated (above). Roadmap finding 4 stays open for them.
- The mocked Playwright bank fixtures send shapes the API does not (`accountCount` on a write, no
  `logoImageId` on a read). They are not typed from the contract.

## Where the review layers ran

pending
