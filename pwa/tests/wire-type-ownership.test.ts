import { readFileSync } from "node:fs";
import path from "node:path";
import { describe, expect, it } from "vitest";
import { WireTypes, type OpenApiPaths, type WireCall } from "./_wireTypes";

/**
 * Every JSON body an adapter sends or reads is typed by the API's generated contract.
 *
 * `ApiOperations` is only worth generating if the adapters read it: an interface written beside an adapter
 * describes the API of the day it was typed, compiles for ever, and turns a renamed member into a
 * `malformed-response-envelope` in front of the user. So each call on the `HttpClient` port is resolved to its
 * operation (its `API_ENDPOINTS` key and its verb, against `api/openapi.json`) and its two types are read
 * from the type checker:
 *
 *  - every member they name exists in the contract at that position;
 *  - every member holding a value is DECLARED by `apiContract.generated.ts`. `Pick`, `Omit`, `Partial` and an
 *    intersection keep that declaration, so an adapter may narrow what it was given and cannot restate it;
 *  - the request body is assignable to the operation's. The port accepts any `TBody`, so nothing else
 *    compares the two.
 *
 * An operation the API registers as untyped states `unknown` and is not judged. Nothing here is a list of
 * adapters or types: a new call is in the universe because it calls the port.
 *
 * ## Blind spots
 *
 *  - A URL that reaches the call through a variable (the page navigators, the image uploader) names no
 *    operation: its members must still be declared by the generated module, but which operation they belong
 *    to is not checked.
 *  - The types are claims. That a guard proves what its predicate says, or that a cast is true, is its own
 *    adapter's test.
 *  - An answer read as `unknown` or `void` is not judged, nor is a member the adapter never names.
 *  - A member narrowed through an intersection keeps the contract's declaration, so what it is narrowed to is
 *    not compared.
 *  - The query string is built from `URLSearchParams` and has no type here.
 */
const ROOT = path.resolve(__dirname, "..");
const DOCUMENT = path.resolve(ROOT, "../api/openapi.json");
const PROBE = "src/context/__wireTypeProbe.ts";

const PROBE_HEADER = `
import type { HttpClient } from "@/context/shared/http-client/domain/HttpClient";
import { API_ENDPOINTS } from "@/context/shared/http-client/infrastructure/ApiEndpoints";
import type { ApiRequestBody, ApiResponseBody } from "@/context/shared/http-client/infrastructure/apiContract.generated";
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
      "response.data.secondFactorEnabled: not a member the operation states",
      "response.data.secondFactorLocked: not a member the operation states",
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
    ["response.data.id: written by hand instead of taken from the generated contract"],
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
    const operations = new Set(adapters.flatMap(({ operationId }) => operationId ?? []));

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
