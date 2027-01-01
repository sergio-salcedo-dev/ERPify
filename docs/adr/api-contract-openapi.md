# ADR — The API contract: a generated OpenAPI document and the PWA types generated from it

> **Status:** accepted · **Date:** 2026-12-24 · **Scope:** `api/openapi.json`, `api/tests/Support/OpenApi/`,
> `api/tools/openapi/`, `pwa/scripts/generate-api-contract.mjs`, the PWA's HTTP adapters.
>
> Phase 0 of [`erpifai-convergence-roadmap.md`](../erpifai-convergence-roadmap.md). No persistence change.

## Context

The API and the PWA are separate deployables (decided), so they share a contract and nothing else. Before
this decision the API published no description of itself, and the PWA restated every wire shape by hand —
an interface plus a runtime guard private to each adapter. Paths and verbs were already held to the router
(`api/.route-manifest.json`, `pwa/tests/api-endpoint-contract.test.ts`); bodies were held to nothing.

No member name had drifted. What had drifted was looseness: the bank adapter documented `logoImageId` as
"optional on the wire" and read `accountCount` off a create response, while the API sends the first always
and the second never. The cost of the arrangement is the next rename: green on both sides, and a
`malformed-response-envelope` in front of the user.

## Decisions

### D1 — The document is derived from the code, by a generator this repository owns

`make sf.openapi` writes `api/openapi.json` (OpenAPI 3.1) from three sources, none of them a list:

- **Routes** — `debug:router --env=prod`, as the route manifest does and for its reasons. A route is one path
  and one verb; one admitting several, or any, is refused.
- **Requests** — the DTO an action maps with `#[MapRequestPayload]` (body) or `#[MapQueryString]` (query),
  read through TypeInfo so docblock types count. Whether a member may be left out is asked of Symfony's own
  validator: it is required when the value the denormalizer would put in its place (the constructor
  default, or `null`) is refused. Constraints with an exact JSON Schema keyword are translated as far as
  their validator goes; the rest are left out, so a schema is never stricter than validation.
- **Responses** — every action returns `Response`, so the type is read off the action's syntax tree
  (`nikic/php-parser`). The unit is the `return`: every one must return a call to a shared responder (typed
  through the mapper it calls or the class it instantiates, status a constant), a bodiless answer, a
  variable its own method assigned such an answer, or a helper of the same class whose returns pass the same
  rule. One `return` that is anything else makes the whole response underivable.

The generator lives in `api/tests/Support/OpenApi/` — dev-only autoload, so it cannot ship — and boots no
kernel. It refuses rather than approximates; the refusals are listed in `SchemaFactory` and `ResponseReader`.

Discarded: **`nelmio/api-doc-bundle`**. It derives the request half from the same attributes, but it has
nothing to derive a response from when actions return `Response`, so every operation would carry a
hand-written `#[OA\Response]` naming a DTO — an enumeration kept in step by memory. And those attributes
live in `src`, so the bundle and `zircote/swagger-php` would sit in `require`. (The bundle itself could be
registered for dev only; that is not the objection.) Discarded: **a hand-written document with a
conformance test** — honest only where a test exercises it, and a third copy of every shape.

### D2 — A committed artifact, not a route

`api/openapi.json` is generated, committed and read as a file. Nothing serves it: a public description of
every operation of a back-office API is reconnaissance with no consumer, and a route would need an access
decision, a cache policy and a line in three registries.

### D3 — What cannot be derived is listed, never guessed

An action that reads its body by hand or builds its answer by hand states no shape the generator can read.
Such an operation is still in the document — path, verb, `x-untyped` naming the facet — and its response is
`2XX` with no content promised. The reason lives in `api/.openapi-untyped-operations`, one line per facet;
that file and `OpenApiContractGateTest` are where the current numbers are. The generator stops on an
underivable facet with no line and on a line whose facet has become derivable. The number of lines is
pinned in the gate test: a tripwire a reviewer reads, not a ratchet — nothing mechanical stops it rising.

A write that maps no payload DTO is always listed, even when the action takes no `Request`: the sign-in
body is consumed by the firewall before any action runs, so "the action reads nothing" proves nothing.

### D4 — Three shapes are written by hand, and held to the code that emits them

No DTO carries the `data` envelope the responders wrap a resource in, the `pagination` member a search adds,
or the RFC 9457 problem (with the `violations` of a 422). They are the only hand-written schemas.
Three operations answer their DTO with no envelope — the bank total and the two image writes — and say so by
returning through `BareResourceResponder`, which is what the generator reads. Discarded: wrapping them in
`data` for uniformity, a wire change with no reader asking for it; and a flag on `ResourceResponder`, which
would put the exception one argument away from every endpoint.
`DocumentedOperationConformanceTest` pushes a resource, a collection and a page — empty ones included —
and the bare answers, through the real responders and validates the result against a documented operation, then drives a
handful of operations end to end through the kernel; the problem document stays open
(`additionalProperties: true`) because the error contract lets a type add members of its own. Error
statuses are not enumerated per operation: one `default` problem covers every refusal.

### D5 — The serializer and the validator have the last word

Reading types is not running code. `DocumentedSchemaConformanceTest` builds an instance of every resource
DTO a response refers to, pushes it through `ResourceNormalizer` and validates the result against the
committed schema; denormalizes a sample of every request schema into its DTO with unknown members refused;
denormalizes the same payload cut down to what the schema requires and checks no omitted member draws a
violation; and denormalizes every operation's query parameters, as text, into the DTO its action maps. A
`#[SerializedName]`, an `#[Ignore]` or a name converter is invisible to the generator and red here.

### D6 — The PWA's types come from a purpose-built emitter

*Decided by the director under the owner's delegation, 2026-12-24.*

`make pwa.contract` runs `pwa/scripts/generate-api-contract.mjs`, which writes
`src/context/shared/http-client/infrastructure/apiContract.generated.ts`: `ApiSchemas`, `ApiOperations`
keyed by route name, `ApiRequestBody<Id>`, `ApiResponseBody<Id, Status>`. An untyped facet is `unknown`.

The category was weighed, not one package. `openapi-typescript` declares the peer `typescript ^5` and the
compiler's API here is TypeScript 6. `@hey-api/openapi-ts` (peer `>=5.5.3 || >=6.0.0`) and `swagger-typescript-api`
(no TypeScript peer) install cleanly, so a peer range is not the argument. The arguments that hold:

- The input is not a general document. It is a closed subset of JSON Schema this repository itself writes,
  so the emitter's whole job is a dozen keywords.
- The emitter **refuses** a keyword it has no reading for. A general tool reads everything and falls back
  to a wide type, which compiles and checks nothing — the failure this phase exists to remove.
- No lockfile tree and no supply-chain surface for a few hundred lines with no dependency.

Reopen when a consumer needs what a general tool gives: a typed fetch client, a second document.

### D7 — Generated types are infrastructure; domain types stay hand-written

The generated module lives in the `http-client` capability's `infrastructure/`, and only files under an
`infrastructure/` directory may import it. An adapter types its wire shapes from it and maps to its domain
type. The runtime guards stay: a type is a claim about the API, a guard is the check at the boundary.

Every adapter under `pwa/src/context` takes its request and response types from it. `wire-type-ownership.test.ts`
holds that through the type checker rather than through a list: each call on the `HttpClient` port is resolved
to its operation (both, for a conditional URL); every member its types name must exist in the contract there, with a
value the contract's own type admits; a member holding a value must be *declared* by the generated module —
`Pick`, `Omit`, `Partial` and an intersection keep that declaration, a restated interface has none — and the body
must be assignable to the operation's, which nothing else checks because the port accepts any `TBody`. `any`,
`never` and a type parameter are refused wherever they sit, and so is a body sent to an operation that reads none. Discarded: **a dependency-cruiser rule** requiring an adapter to import the
generated module — an adapter that imports it for one operation and restates the next passes; and **typing the
port itself** by operation, which would put a generated infrastructure type in `domain/HttpClient`.

A guard may admit less or more than the contract, and the adapter says which: `Tolerant<Row, "member">` for a
member whose absence is read as a default, `Narrowed<Row, Stated, To>` for one the guard holds to more than the
contract states. `Stated` spells what the contract is expected to say, because a bare intersection hides a change:
a retyped member collapses to `never` and a nullable one disappears. The sign-in body stays hand-typed: the firewall consumes it, so the API does not type it.

## Gates

| Gate | Proves | Does not prove |
| ---- | ------ | -------------- |
| `make php.lint.openapi` (in `php.quality[.dry-run]`) | the committed document is what the code states now; no action is underivable and unregistered | that the derivation is right |
| `OpenApiContractGateTest` | document == route manifest, verb for verb; `x-untyped` == registry; the registry's size is the pinned one | that a registered reason is true |
| `OpenApiGeneratorTest`, `OpenApiOperationReaderTest`, `OpenApiSchemaFactoryTest` | each refusal and each reading, on fixtures | anything about the real tree |
| `DocumentedSchemaConformanceTest` | each schema describes what the serializer writes and the DTO accepts, on one instance | the `null` arm of a member, every enum case |
| `DocumentedOperationConformanceTest` | the envelopes, and the operations it names end to end | the operations it does not name; any header |
| `make pwa.contract.dry-run` (in `pwa.quality[.dry-run]`) | the committed PWA types are what the document yields | that an adapter uses them |
| `wire-type-ownership.test.ts` (in `pwa.test.unit`) | every JSON body sent or read through the `HttpClient` port is typed by the operation it calls | that a guard proves its type or a cast is true; which operation a URL received as a parameter names (the page navigators, the organization's next page, the image uploader, the Mercure authorize path); a call through a bound method or an `any` receiver; the query string; a request that does not go through the port (the raw `fetch` of the dev hot reload and of the profiler toolbar); the problem document of a refusal |
| `tsc` over a migrated adapter and its type assertions | a renamed, retyped or removed member no longer compiles | a renamed **optional** member that arrives through a spread or a whole variable; written or read by name it is an error, and the proof `code`, which is spread, has its own pin (`passwordProofContract.test.ts`) |

What stays outside every gate: an answer produced by a helper the controller inherits or takes from a trait
is refused, not read, and one returned through a collaborator's method is refused too — but a response a
**listener** rewrites is invisible; so are a query parameter or header an action reads by hand off the
`Request` (the upload route's filename parameter is one), the format of a path parameter, and every error status. Full list:
`api/tools/openapi/dump.sh`.

## Consequences

- Changing a wire shape is three commands — `make sf.openapi`, `make pwa.contract`, and whatever `tsc` then
  asks for — and both generated files are part of the diff a reviewer reads.
- A new action whose answer is assembled by hand does not pass `php.quality` until it states a DTO or
  registers a reason. That is the intended pressure.
- **The cost is code this repository now owns.** Measured at this decision: the generator and its two
  entry scripts are ~3,000 lines in 23 files, the emitter ~350, and their tests and fixtures ~2,300. Nobody
  upstream maintains them. They are tested by the unit and functional tests in the table above, which run in
  `make php.unit` and `npx vitest run`.
- **Two dev dependencies carry it.** A `symfony/type-info` major that reshapes the `Type` hierarchy breaks
  `TypeSchemas`, `ResourceTyper` and `ResourceSample`; a `nikic/php-parser` major that renames node classes
  breaks `MethodScope`, `ResponseReader` and `ResourceTyper`. Both fail loudly — the generator stops or its
  tests red — and neither ships, but a Symfony major now includes this work.
- What is left untyped has no JSON body to state — image and document bytes, writes that read no body — or, for
  the sign-in, is read by the firewall rather than by an action.
