import { readdirSync, readFileSync } from "node:fs";
import path from "node:path";
import { describe, expect, it } from "vitest";
import { generate, typeOf } from "../../scripts/generate-api-contract.mjs";

/**
 * The emitter that turns `api/openapi.json` into the transport types the adapters compile against,
 * and the three committed files it sits between.
 *
 * The emitter is held to behaviour: each schema shape the API's generator writes has a TypeScript
 * reading, an operation facet the API does not type reads `unknown` rather than a guess, and a
 * keyword with no reading is an error instead of a silent `unknown`.
 *
 * The committed files are held to each other. The generated module must be what the emitter
 * produces from the committed document, and the document must list exactly the operations of
 * `api/.route-manifest.json` — the inventory `api-endpoint-contract.test.ts` holds every
 * `API_ENDPOINTS` constant and call-site verb to. So a constant that passes that gate names an
 * operation this document describes, and the types an adapter imports are that operation's.
 * The generated module is transport: only a file under an `infrastructure/` directory may name it.
 *
 * A green proves nothing about whether the document is true of the API (the API's own gates do
 * that), nor that an adapter uses the generated type for the endpoint it actually calls.
 */
const PWA_ROOT = path.resolve(__dirname, "../..");
const DOCUMENT = path.resolve(PWA_ROOT, "../api/openapi.json");
const MANIFEST = path.resolve(PWA_ROOT, "../api/.route-manifest.json");
const GENERATED = path.join(
  PWA_ROOT,
  "src/context/shared/http-client/infrastructure/apiContract.generated.ts",
);

const SRC_ROOT = path.join(PWA_ROOT, "src");

const MIN_OPERATIONS = 40;
const MIN_SOURCE_FILES = 100;

interface Operation {
  operationId: string;
}

function readJson<T>(file: string): T {
  return JSON.parse(readFileSync(file, "utf8")) as T;
}

describe("the API contract emitter", () => {
  it("reads each schema shape the API writes", () => {
    expect(typeOf({ type: "string", maxLength: 3 }, "x")).toBe("string");
    expect(typeOf({ type: "integer", minimum: 0 }, "x")).toBe("number");
    expect(typeOf({ type: ["string", "null"], format: "uuid" }, "x")).toBe("string | null");
    expect(typeOf({ type: "string", enum: ["A", "B"] }, "x")).toBe('"A" | "B"');
    expect(typeOf({ $ref: "#/components/schemas/Bank" }, "x")).toBe('ApiSchemas["Bank"]');
    expect(typeOf({ type: "array", items: { type: ["string", "null"] } }, "x")).toBe(
      "(string | null)[]",
    );
    expect(typeOf({ anyOf: [{ $ref: "#/components/schemas/A" }, { type: "null" }] }, "x")).toBe(
      'ApiSchemas["A"] | null',
    );
    expect(typeOf({ type: ["array", "object"] }, "x")).toBe("unknown[] | Record<string, never>");
    expect(typeOf({}, "x")).toBe("unknown");
  });

  it("marks a member optional exactly when the schema does not require it", () => {
    const type = typeOf(
      {
        type: "object",
        properties: { id: { type: "string" }, "correlation-id": { type: "string" } },
        required: ["id"],
        additionalProperties: false,
      },
      "x",
    );

    expect(type).toContain("id: string;");
    expect(type).toContain('"correlation-id"?: string;');
  });

  it("refuses a schema keyword it has no reading for", () => {
    expect(() => typeOf({ type: "string", pattern: "^a$" }, "Bank.name")).toThrow(
      'Bank.name: the schema keyword "pattern"',
    );
    expect(() => typeOf({ $ref: "https://elsewhere/x" }, "x")).toThrow("components.schemas");
  });

  it("types an operation's request and responses, and leaves an untyped facet unknown", () => {
    const generated: string = generate({
      components: { schemas: { Bank: { type: "object", properties: { id: { type: "string" } } } } },
      paths: {
        "/banks/{id}": {
          put: {
            operationId: "bank_update",
            parameters: [{ name: "id", in: "path", required: true, schema: { type: "string" } }],
            requestBody: {
              content: { "application/json": { schema: { $ref: "#/components/schemas/Bank" } } },
            },
            responses: {
              200: {
                content: { "application/json": { schema: { $ref: "#/components/schemas/Bank" } } },
              },
              204: { description: "No body." },
              default: { $ref: "#/components/responses/Problem" },
            },
          },
          get: {
            operationId: "bank_logo",
            responses: { "2XX": { description: "Not typed" }, default: {} },
            "x-untyped": { response: "bytes", request: "bytes" },
          },
        },
      },
    });

    expect(generated).not.toContain("/banks/");
    expect(generated).toMatch(/pathParams: \{\s+id: string;\s+\};/);
    expect(generated).toContain('requestBody: ApiSchemas["Bank"];');
    expect(generated).toMatch(/200: ApiSchemas\["Bank"\];\s+204: undefined;/);
    expect(generated).toMatch(/bank_logo: \{[\s\S]*?requestBody: unknown;\s+responses: unknown;/);
  });
});

function sourceFiles(directory: string): string[] {
  return readdirSync(directory, { withFileTypes: true }).flatMap((entry) => {
    const file = path.join(directory, entry.name);

    if (entry.isDirectory()) {
      return sourceFiles(file);
    }

    return /\.tsx?$/.test(entry.name) ? [file] : [];
  });
}

describe("the committed API contract", () => {
  it("is imported by infrastructure adapters only", () => {
    const files = sourceFiles(SRC_ROOT);
    const importers = files.filter(
      (file) => file !== GENERATED && readFileSync(file, "utf8").includes("apiContract.generated"),
    );

    expect(files.length).toBeGreaterThanOrEqual(MIN_SOURCE_FILES);
    expect(importers.length).toBeGreaterThanOrEqual(1);
    expect(
      importers.filter((file) => !file.includes(`${path.sep}infrastructure${path.sep}`)),
    ).toEqual([]);
  });

  it("is what the emitter produces from the committed document", () => {
    expect(readFileSync(GENERATED, "utf8")).toBe(generate(readJson(DOCUMENT)));
  });

  it("lists exactly the operations of the route manifest the endpoint registry is held to", () => {
    const document = readJson<{ paths: Record<string, Record<string, Operation>> }>(DOCUMENT);
    const manifest = readJson<Record<string, { path: string; methods: string[] }>>(MANIFEST);

    const documented = Object.entries(document.paths)
      .flatMap(([route, verbs]) =>
        Object.keys(verbs).map((verb) => `${verb.toUpperCase()} ${route}`),
      )
      .sort();
    const routed = Object.values(manifest)
      .flatMap((route) => route.methods.map((method) => `${method} ${route.path}`))
      .sort();

    expect(documented.length).toBeGreaterThanOrEqual(MIN_OPERATIONS);
    expect(documented).toEqual(routed);
  });
});
