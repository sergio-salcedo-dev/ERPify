import { readFileSync } from "node:fs";
import path from "node:path";
import { describe, expect, it } from "vitest";
import { WireTypes, type OpenApiPaths, type WireCall } from "./_wireTypes";

/**
 * Every JSON body sent or read through the `HttpClient` port is typed by the API's generated contract.
 *
 * `ApiOperations` is only worth generating if the adapters read it: an interface written beside an adapter
 * describes the API of the day it was typed, compiles for ever, and turns a renamed member into a
 * `malformed-response-envelope` in front of the user. So each call on the `HttpClient` port is resolved to its
 * operation (its `API_ENDPOINTS` key and its verb, against `api/openapi.json`) and its two types are read
 * from the type checker:
 *
 *  - every member they name exists in the contract at that position, holding a value the contract's own type
 *    admits there: a list against a list, an object against an object, a scalar assignable to the stated one;
 *  - `any`, `never` and a type parameter are refused wherever they sit, since each says nothing about the wire;
 *  - every member holding a value is DECLARED by `apiContract.generated.ts`. `Pick`, `Omit`, `Partial` and an
 *    intersection keep that declaration, so an adapter may narrow what it was given and cannot restate it;
 *  - the request body is assignable to the operation's. The port accepts any `TBody`, so nothing else
 *    compares the two.
 *
 * A facet the API registers as untyped states `unknown` and its answer is not judged. A body sent to one is
 * refused unless its registered reason writes the JSON body out, which only the sign-in does. Nothing here is a list of
 * adapters or types: a new call is in the universe because it calls the port.
 *
 * ## Blind spots
 *
 *  - A URL received as a parameter (the page navigators, the organization's next page, the image uploader, the
 *    Mercure authorize path) names no operation: its members must still be declared by the generated module, but
 *    which operation they belong to is not checked. One held in a constant is followed.
 *  - The types are claims. That a guard proves what its predicate says, or that a cast is true, is its own
 *    adapter's test.
 *  - An answer read as `unknown` or `void` is not judged, nor is a member the adapter never names.
 *  - A narrowing hides a member the API makes nullable unless its adapter spells what it expects (`Narrowed`).
 *  - A call through a bound method, or on a receiver typed `any`, is not recognised as a call on the port.
 *  - A file read through the `FileDownloader` port: its answer is bytes, with no member to type.
 *  - A request that does not go through the port: the raw `fetch` of the dev hot reload and the profiler toolbar.
 *  - The problem document of a refusal, which the transport reads and no operation states.
 *  - The query string is built from `URLSearchParams` and has no type here.
 */
const ROOT = path.resolve(__dirname, "..");
const DOCUMENT = path.resolve(ROOT, "../api/openapi.json");
const PROBE = "src/context/__wireTypeProbe.ts";

const PROBE_HEADER = `
import type { HttpClient } from "@/context/shared/http-client/domain/HttpClient";
import { API_ENDPOINTS } from "@/context/shared/http-client/infrastructure/ApiEndpoints";
import type { ApiRequestBody, ApiResponseBody } from "@/context/shared/http-client/infrastructure/apiContract.generated";
import type { FetchHttpClient } from "@/context/shared/http-client/infrastructure/FetchHttpClient";
import type { Tolerant } from "@/context/shared/http-client/infrastructure/Tolerant";
declare const http: HttpClient;
declare const link: string;
`;

const report = (calls: readonly WireCall[]) =>
  calls.flatMap(({ file, line, violations }) =>
    violations.map((violation) => `${file}:${line} ${violation}`),
  );

/** One call per case, each compiled in the same program as the adapters. */
const PROBES: readonly (readonly [name: string, source: string, expected: readonly string[]])[] = [
  [
    "admits the contract's own types",
    `http.get<ApiResponseBody<"backoffice_bank_get", 200>>(API_ENDPOINTS.BACKOFFICE.BANKS.DETAILS("1"));`,
    [],
  ],
  [
    "admits a row re-wrapped and tolerated",
    `http.get<{ data: Tolerant<ApiResponseBody<"iam_me", 200>["data"], "hasAvatar"> }>(API_ENDPOINTS.IDENTITY.ME);`,
    [],
  ],
  [
    "refuses an answer restated by hand, though it says the same",
    `http.get<{ total: number }>(API_ENDPOINTS.BACKOFFICE.BANKS.COUNT);`,
    ["response.total: written by hand instead of taken from the generated contract"],
  ],
  [
    "refuses a member the operation does not state",
    `http.get<{ data: ApiResponseBody<"backoffice_user_get", 200>["data"][] }>(\`\${API_ENDPOINTS.BACKOFFICE.USERS.LIST}?limit=1\`);`,
    [
      "response.data[].secondFactorEnabled: not a member the operation states",
      "response.data[].secondFactorLocked: not a member the operation states",
    ],
  ],
  [
    "refuses an answer typed any",
    `http.get<any>(API_ENDPOINTS.IDENTITY.ME);`,
    ["response: any, which states nothing"],
  ],
  [
    "refuses a hand-written answer read from a followed link",
    `http.get<{ data: { id: string }[] }>(link);`,
    ["response.data[].id: written by hand instead of taken from the generated contract"],
  ],
  [
    "admits a typed body",
    `const typed: ApiRequestBody<"identity_forgot_password"> = { email: "" }; http.post(API_ENDPOINTS.BACKOFFICE.FORGOT_PASSWORD, typed);`,
    [],
  ],
  [
    "refuses a body written at the call",
    `http.post(API_ENDPOINTS.BACKOFFICE.FORGOT_PASSWORD, { email: "" });`,
    ["request.email: written by hand instead of taken from the generated contract"],
  ],
  [
    "refuses the body of another operation",
    `declare const partial: Pick<ApiRequestBody<"backoffice_bank_create">, "name">; http.post(API_ENDPOINTS.BACKOFFICE.BANKS.CREATE, partial);`,
    [
      'request: Pick<{ name: string; shortName: string; }, "name"> is not what the operation takes ({ name: string; shortName: string; })',
    ],
  ],
  [
    "refuses a hand-written body sent to a URL held in a variable",
    `http.post(link, { email: "" });`,
    ["request.email: written by hand instead of taken from the generated contract"],
  ],
  [
    "refuses a path and verb the API does not publish",
    `http.put(API_ENDPOINTS.IDENTITY.ME, undefined);`,
    ["put /api/v1/me is no operation of the generated contract"],
  ],
  [
    "leaves a facet the API does not type alone",
    `http.post(API_ENDPOINTS.BACKOFFICE.LOGIN, { email: "", password: "" });`,
    [],
  ],
  [
    "refuses a type parameter in an answer",
    `const helper = <T>(url: string) => http.get<T>(url); helper(API_ENDPOINTS.IDENTITY.ME);`,
    ["response: a type parameter, which states nothing at this call"],
  ],
  [
    "refuses a type parameter in a body",
    `const helper = <B>(body: B) => http.post(API_ENDPOINTS.BACKOFFICE.FORGOT_PASSWORD, body); helper(1);`,
    ["request: a type parameter, which states nothing at this call"],
  ],
  [
    "refuses any inside the contract's own member",
    `http.get<ApiResponseBody<"iam_my_sessions", 200> & { data: any[] }>(API_ENDPOINTS.IDENTITY.SESSIONS);`,
    ["response.data[]: any, which states nothing"],
  ],
  [
    "refuses an index signature the operation does not state",
    `http.get<Record<string, any>>(API_ENDPOINTS.IDENTITY.ME);`,
    ["response: an index signature the operation does not state"],
  ],
  [
    "refuses any under an index signature read from a followed link",
    `http.get<Record<string, any>>(link);`,
    ["response[*]: any, which states nothing"],
  ],
  [
    "refuses a value where the operation states an object",
    `http.get<string>(API_ENDPOINTS.IDENTITY.ME);`,
    [
      "response: string, where the operation states { data: { id: string; email: string; roles: string[]; permissions: string[]; hasAvatar: boolean; secondFactorEnabled: boolean; memberships: { id: string; organizationName: string; active: boolean; }[]; chooseOrganization: boolean; sessionTag: string; }; }",
    ],
  ],
  [
    "refuses a list where the operation states an object",
    `http.get<ApiResponseBody<"backoffice_bank_count", 200>[]>(API_ENDPOINTS.BACKOFFICE.BANKS.COUNT);`,
    ["response: a list, where the operation states none"],
  ],
  [
    "refuses an object where the operation states a list",
    `http.get<{ data: ApiResponseBody<"iam_my_sessions", 200>["data"][number] }>(API_ENDPOINTS.IDENTITY.SESSIONS);`,
    ["response.data: an object, where the operation states none"],
  ],
  [
    "refuses a narrowing that no longer overlaps the contract",
    `http.get<ApiResponseBody<"backoffice_bank_count", 200> & { total: string }>(API_ENDPOINTS.BACKOFFICE.BANKS.COUNT);`,
    ["response.total: never, which no answer satisfies"],
  ],
  [
    "refuses a member another operation states with a wider type",
    `declare const proof: ApiRequestBody<"iam_me_mint_recovery_secret">; http.post<typeof proof, { data: Pick<ApiResponseBody<"iam_me_get_recovery_secret", 200>["data"], "mintedAt"> }>(API_ENDPOINTS.IDENTITY.RECOVERY_SECRET_MINT, proof);`,
    ["response.data.mintedAt: null, where the operation states string"],
  ],
  [
    "judges both branches of a conditional URL",
    `http.get<ApiResponseBody<"backoffice_bank_count", 200>>(link ? API_ENDPOINTS.BACKOFFICE.BANKS.COUNT : API_ENDPOINTS.IDENTITY.ME);`,
    ["response.total: not a member the operation states"],
  ],
  [
    "resolves an endpoint held in a constant or destructured",
    `const { ME: me } = API_ENDPOINTS.IDENTITY; const url = \`\${me}?x=1\`; http.get<ApiResponseBody<"backoffice_bank_count", 200>>(url);`,
    ["response.total: not a member the operation states"],
  ],
  [
    "reads a call through part of the port",
    `declare const part: Pick<HttpClient, "get">; part.get<{ total: number }>(API_ENDPOINTS.BACKOFFICE.BANKS.COUNT);`,
    ["response.total: written by hand instead of taken from the generated contract"],
  ],
  [
    "reads a call through a class that implements the port",
    `declare const transport: FetchHttpClient; transport.get<{ total: number }>(API_ENDPOINTS.BACKOFFICE.BANKS.COUNT);`,
    ["response.total: written by hand instead of taken from the generated contract"],
  ],
  [
    "reads a call through an indexed member",
    `http["get"]<{ total: number }>(API_ENDPOINTS.BACKOFFICE.BANKS.COUNT);`,
    ["response.total: written by hand instead of taken from the generated contract"],
  ],
  [
    "reads a call through a destructured method",
    `const { get } = http; get<{ total: number }>(API_ENDPOINTS.BACKOFFICE.BANKS.COUNT);`,
    ["response.total: written by hand instead of taken from the generated contract"],
  ],
  [
    "refuses a body sent to an operation that reads none",
    `http.post(API_ENDPOINTS.IDENTITY.SESSIONS_REVOKE_OTHERS, { reason: "" });`,
    ["request: a body, which the operation does not read"],
  ],
];

describe("wire types belong to the generated contract", () => {
  const document = JSON.parse(readFileSync(DOCUMENT, "utf8")) as OpenApiPaths;
  const calls = new WireTypes(ROOT, document, {
    [PROBE]: PROBE_HEADER + PROBES.map(([, source]) => `{ ${source} }`).join("\n"),
  }).calls();
  const probed = calls.filter(({ file }) => file === PROBE);
  const adapters = calls.filter(({ file }) => file !== PROBE);

  it("holds for every call an adapter makes", () => {
    expect(report(adapters)).toEqual([]);
  });

  it("reads the adapters rather than an empty universe", () => {
    const operations = new Set(adapters.flatMap(({ operationIds }) => operationIds));

    expect(operations.size).toBeGreaterThanOrEqual(40);
    expect([...new Set(adapters.map(({ verb }) => verb))].sort()).toEqual([
      "delete",
      "get",
      "patch",
      "post",
      "put",
      "putRaw",
    ]);
  });

  it.each(PROBES.map(([name, , expected], index) => ({ name, expected, index })))(
    "$name",
    ({ expected, index }) => {
      expect(probed).toHaveLength(PROBES.length);
      expect(probed[index].violations).toEqual(expected);
    },
  );
});
