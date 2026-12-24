# ADR — The API contract: a generated OpenAPI document and the PWA types generated from it

> **Status:** accepted · **Date:** 2026-12-24 · **Scope:** `api/openapi.json`, `api/tests/Support/OpenApi/`,
> `api/tools/openapi/`, `pwa/scripts/generate-api-contract.mjs`, the PWA's HTTP adapters.
>
> Phase 0 of [`erpifai-convergence-roadmap.md`](../erpifai-convergence-roadmap.md). No persistence change.

## Context

The API and the PWA are separate deployables (decided), so they share a contract and nothing else.
Measured on `main` before this decision:

- The API published no description of itself: 67 production routes, 28 of them mapping a body into one of
  26 request DTOs with `#[StrictRequestPayload]`, 8 mapping a query DTO, and 28 resource DTOs.
- The PWA restated every one of those shapes by hand, as an interface plus a runtime guard private to each
  adapter. Paths and verbs were already held to the router (`api/.route-manifest.json` and
  `pwa/tests/api-endpoint-contract.test.ts`); bodies were held to nothing — that gate's own header says so.
- No member name had drifted. What had drifted was looseness: the bank adapter documented `logoImageId`
  as "optional on the wire" and read `accountCount` off a create response, and the API sends the first
  always and the second never. Nothing could have said so.

The cost of that arrangement is not today's drift but tomorrow's: a renamed resource property is a green
build on both sides and a `malformed-response-envelope` in front of the user.

## Decisions

### D1 — The document is derived from the code, by a generator this repository owns

`make sf.openapi` writes `api/openapi.json` (OpenAPI 3.1) from three sources, none of them a list:

- **Routes** — `debug:router --env=prod`, as the route manifest does and for its reasons: the public path
  is the `#[Route]` path under a per-directory prefix, and only the prod router leaves out `/api/test/*`,
  `/api/v1/dev/*` and the profiler.
- **Requests** — the DTO an action maps with `#[MapRequestPayload]` (body) or `#[MapQueryString]` (query),
  read through TypeInfo so docblock types count. A member is required when the denormalizer has nothing to
  put in its place: no constructor default and not nullable, or a `NotBlank`/`NotNull` that refuses the
  stand-in. Constraints with an exact JSON Schema keyword are translated; the rest are left out, so a
  schema is never stricter than validation.
- **Responses** — every action returns `Response`, so the type is read off the action's syntax tree
  (`nikic/php-parser`): each call to a shared responder is an answer, its argument is typed through the
  return type of the mapper it calls or the class it instantiates, and its status is a constant. The
  `data` envelope and the `pagination` member are added by responder, as the responders add them.

The generator lives in `api/tests/Support/OpenApi/` — dev-only autoload, so it cannot ship — and boots no
kernel.

Discarded: **`nelmio/api-doc-bundle`**. It derives the request half from the same attributes, but it has
nothing to derive a response from when actions return `Response`, so every one of 67 operations would
carry a hand-written `#[OA\Response]` naming a DTO — an enumeration kept in step by memory, which is the
shape this repository has stopped accepting. It would also put a bundle and `zircote/swagger-php` in
`require` (the attributes live in `src`), register it in the prod kernel, and make the app's Composer tree
answer to a documentation tool. Discarded: **a hand-written document with a conformance test**. It is
honest only where a test exercises it, and it adds a third copy of every shape.

### D2 — A committed artifact, not a route

`api/openapi.json` is generated, committed and read as a file. Nothing serves it: a public description of
every operation of a back-office API is reconnaissance the product has no consumer for, and a route would
need an access decision, a cache policy and a line in three registries. It sits at the api root beside
`.route-manifest.json`, visibly named because another deployable reads it.

### D3 — What cannot be derived is listed, never guessed

An action that reads its body by hand or builds its answer by hand states no shape the generator can read.
Such an operation is still in the document — path, verb, `x-untyped` naming the facet — and its response
is `2XX` with no content promised. The reason lives in `api/.openapi-untyped-operations`, one line per
facet. The generator stops on an underivable facet with no line and on a line whose facet has become
derivable, and a ceiling in `OpenApiContractGateTest` is lowered as lines go, so the registry shrinks and
cannot grow unnoticed.

A write that maps no payload DTO is always listed, even when the action takes no `Request`: the sign-in
body is consumed by the firewall before any action runs, so "the action reads nothing" proves nothing.

Today: 67 operations, 51 typed in full, 16 with one or two untyped facets (18 lines). Ten are responses:
four byte streams, three health probes and three bare `{ imageId }` / `{ total }` answers assembled as
array literals. Eight are writes that map no payload DTO: three carry raw bytes, one is the sign-in the
firewall consumes, four read nothing.

### D4 — Two shapes are written by hand, and held to the code that emits them

`Pagination` and `ProblemDetails` have no DTO property list: `PaginationMeta::toArray()` and
`ProblemDetails::toArray()` build arrays. They are the only hand-written schemas, and
`DocumentedSchemaConformanceTest` validates what those methods return against them. Every operation
answers a refusal with the one `Problem` response under `default`; error statuses are not enumerated per
operation, because the status of a refusal is decided by a marker interface far from the action.

### D5 — The serializer has the last word

Reading types is not running code. `DocumentedSchemaConformanceTest` builds an instance of every resource
DTO a response refers to, pushes it through `ResourceNormalizer` — the service the responders use — and
validates the result against the committed schema; and it turns every request schema into a sample
payload and denormalizes it into its DTO with unknown members refused. A `#[SerializedName]`, an
`#[Ignore]` or a name converter is invisible to the generator and red here (measured).

### D6 — The PWA's types come from a purpose-built emitter, not `openapi-typescript`

`make pwa.contract` runs `pwa/scripts/generate-api-contract.mjs`, which writes
`src/context/shared/http-client/infrastructure/apiContract.generated.ts`: `ApiSchemas`, `ApiOperations`
keyed by route name, `ApiRequestBody<Id>` and `ApiResponseBody<Id, Status>`. An untyped facet is `unknown`.

Discarded: **`openapi-typescript`** 7.13. Its peer range is `typescript ^5` and this tree is on TypeScript
6, so installing it means an `overrides` entry asserting a compatibility its authors have not, plus
`@redocly/openapi-core` and its transitive tree in the lockfile — for a document that uses a closed subset
of JSON Schema this repository itself writes. The emitter is ~300 lines with no dependency, and it
refuses a keyword it has no reading for instead of emitting `unknown`. Reopen when a consumer needs
something a general tool gives (a typed fetch client, a second document).

### D7 — Generated types are infrastructure; domain types stay hand-written

The generated module lives in the `http-client` capability's `infrastructure/`. An adapter types its wire
shapes from it and maps to its domain type, so `domain/` never imports it and the mapping line is where a
rename stops the build. The runtime guards stay: a type is a claim about the API and a guard is the check
at the boundary.

Migrated: the bank context's HTTP adapters (`ApiBankRepository`, and `ApiBankSearchNavigator` through its
guard). Not migrated: bank accounts, users, audit, identity, sessions, documents, health — each is the
same mechanical step, taken when the adapter is next touched or as phase 4 inventories them.

## Gates

| Gate | Proves | Does not prove |
| ---- | ------ | -------------- |
| `make php.lint.openapi` (in `php.quality[.dry-run]`) | the committed document is what the code states now | that the derivation is right |
| `OpenApiContractGateTest` | document == route manifest, verb for verb; `x-untyped` == registry; the registry only shrinks | that a registered reason is true |
| `DocumentedSchemaConformanceTest` | each schema describes what the serializer writes / accepts, on one instance | the `null` arm of a member, every enum case, validation |
| `make pwa.contract.dry-run` (in `pwa.quality[.dry-run]`) | the committed PWA types are what the document yields | that an adapter uses them |
| `tsc`, over a migrated adapter | a renamed or removed member no longer compiles | anything about an unmigrated adapter |

Blind spots in full: `api/tools/openapi/dump.sh`. The two that matter most: a response rewritten by a
listener or returned through a collaborator not named `…Responder` is invisible, and a query parameter or
header read by hand off the `Request` is absent from the document.

## Consequences

- Changing a wire shape is three commands — `make sf.openapi`, `make pwa.contract`, and whatever `tsc`
  then asks for — and both generated files are part of the diff a reviewer reads.
- A new action whose answer is assembled by hand does not pass `php.quality` until it states a DTO or
  registers a reason. That is the intended pressure.
- The untyped operations are where the next contract work is: a resource DTO for the three health probes
  and the three bare answers would remove six lines.
