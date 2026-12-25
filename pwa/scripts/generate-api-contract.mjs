#!/usr/bin/env node
/**
 * Turns `api/openapi.json` into the TypeScript the PWA's adapters compile against.
 *
 *     node scripts/generate-api-contract.mjs           write the generated file
 *     node scripts/generate-api-contract.mjs --check   exit 1 when the committed file is stale
 *
 * The document is generated from the API's own code (`make sf.openapi`), so this file is the second
 * half of one chain: rename a member of a resource DTO and the document changes, this output
 * changes, and every adapter that reads the old name stops compiling.
 *
 * It is a purpose-built emitter rather than a general OpenAPI tool because the input is not a
 * general document. The API's generator writes a small, closed subset of JSON Schema — the keywords
 * {@link typeOf} handles — and anything outside it is refused here by name instead of being emitted
 * as `unknown`, which would read as a type and check nothing.
 *
 * An operation facet the document marks `x-untyped` becomes `unknown`: an adapter can still name
 * the operation, and cannot pretend to know the shape.
 *
 * An operation is keyed by the API's route name and carries no path and no verb. `ApiEndpoints.ts`
 * is the one place a path is written, and `api-endpoint-contract.test.ts` holds it to the router.
 */
import { readFileSync, writeFileSync } from "node:fs";
import path from "node:path";
import { fileURLToPath } from "node:url";

const PWA_ROOT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), "..");
const DOCUMENT = path.resolve(PWA_ROOT, "../api/openapi.json");
const OUTPUT = path.join(
  PWA_ROOT,
  "src/context/shared/http-client/infrastructure/apiContract.generated.ts",
);

const REF_PREFIX = "#/components/schemas/";
const JSON_MEDIA_TYPE = "application/json";
const PRIMITIVES = {
  string: "string",
  integer: "number",
  number: "number",
  boolean: "boolean",
  null: "null",
};
/** Keywords that constrain a value without changing its TypeScript type. */
const ANNOTATIONS = new Set([
  "minLength",
  "maxLength",
  "minItems",
  "maxItems",
  "minProperties",
  "minimum",
  "maximum",
  "exclusiveMinimum",
  "exclusiveMaximum",
  "format",
]);
const STRUCTURAL = new Set([
  "type",
  "properties",
  "required",
  "additionalProperties",
  "items",
  "enum",
  "anyOf",
  "$ref",
]);

const HEADER = `/**
 * GENERATED from api/openapi.json by scripts/generate-api-contract.mjs. Do not edit.
 *
 * Regenerate with \`make pwa.contract\` after \`make sf.openapi\`; \`make pwa.contract.dry-run\`
 * (part of \`pwa.quality\`) fails when this file is stale.
 */
`;

function quoteKey(name) {
  return /^[A-Za-z_$][\w$]*$/.test(name) ? name : JSON.stringify(name);
}

function indent(text, depth) {
  return text.replaceAll("\n", `\n${"  ".repeat(depth)}`);
}

function assertKnownKeywords(schema, where) {
  for (const keyword of Object.keys(schema)) {
    if (!STRUCTURAL.has(keyword) && !ANNOTATIONS.has(keyword)) {
      throw new Error(`${where}: the schema keyword "${keyword}" has no TypeScript reading here.`);
    }
  }
}

function objectType(schema, where) {
  const properties = schema.properties ?? {};
  const required = new Set(schema.required ?? []);

  for (const name of required) {
    if (!(name in properties)) {
      throw new Error(`${where}: "${name}" is required but is not among the properties.`);
    }
  }

  const members = Object.entries(properties).map(
    ([name, member]) =>
      `${quoteKey(name)}${required.has(name) ? "" : "?"}: ${typeOf(member, `${where}.${name}`)};`,
  );
  const extra = schema.additionalProperties;

  // Only `additionalProperties: false` closes an object. Left out, or `true`, it admits anything.
  if (extra !== false) {
    const value = extra === undefined || extra === true ? "unknown" : typeOf(extra, `${where}[]`);

    if (members.length === 0) {
      return value === "unknown"
        ? "Record<string, unknown>"
        : `{\n  [key: string]: ${indent(value, 1)};\n}`;
    }

    members.push("[key: string]: unknown;");
  }

  return members.length === 0
    ? "Record<string, never>"
    : `{\n  ${indent(members.join("\n"), 1)}\n}`;
}

function singleType(type, schema, where) {
  if (type === "object") {
    return objectType(schema, where);
  }

  if (type === "array") {
    const items = schema.items === undefined ? "unknown" : typeOf(schema.items, `${where}[]`);

    return /[|&]/.test(items) ? `(${items})[]` : `${items}[]`;
  }

  if (!(type in PRIMITIVES)) {
    throw new Error(`${where}: the schema type "${type}" has no TypeScript reading here.`);
  }

  return PRIMITIVES[type];
}

/**
 * The TypeScript type of one schema node. An empty schema is `unknown`: the document uses it for
 * a value the API itself declares as anything.
 */
export function typeOf(schema, where) {
  assertKnownKeywords(schema, where);

  // A closed set of values is the tightest thing a schema says, whatever it sits beside: a `$ref` to
  // an enum narrowed by a `Choice`, a nullable member whose set then includes `null`.
  if (Array.isArray(schema.enum)) {
    if (schema.enum.length === 0) {
      throw new Error(`${where}: an empty enum admits no value.`);
    }

    return schema.enum.map((value) => JSON.stringify(value)).join(" | ");
  }

  if (typeof schema.$ref === "string") {
    const siblings = Object.keys(schema).filter((keyword) => keyword !== "$ref");

    if (!schema.$ref.startsWith(REF_PREFIX)) {
      throw new Error(`${where}: "${schema.$ref}" does not point into components.schemas.`);
    }

    if (siblings.some((keyword) => STRUCTURAL.has(keyword))) {
      throw new Error(`${where}: a $ref carries "${siblings.join('", "')}" beside it.`);
    }

    return `ApiSchemas[${JSON.stringify(schema.$ref.slice(REF_PREFIX.length))}]`;
  }

  if (Array.isArray(schema.anyOf)) {
    return schema.anyOf.map((member, index) => typeOf(member, `${where}|${index}`)).join(" | ");
  }

  if (schema.type === undefined) {
    return "unknown";
  }

  return [schema.type]
    .flat()
    .map((type) => singleType(type, schema, where))
    .join(" | ");
}

function jsonBody(content, where) {
  const media = content?.[JSON_MEDIA_TYPE];

  if (media === undefined) {
    throw new Error(`${where}: a body is declared with no ${JSON_MEDIA_TYPE} schema.`);
  }

  return typeOf(media.schema, where);
}

function parametersType(parameters, location, where) {
  const members = parameters
    .filter((parameter) => parameter.in === location)
    .map(
      (parameter) =>
        `${quoteKey(parameter.name)}${parameter.required ? "" : "?"}: ${typeOf(parameter.schema, `${where}.${parameter.name}`)};`,
    );

  return members.length === 0 ? "never" : `{\n  ${indent(members.join("\n"), 1)}\n}`;
}

function responsesType(operation, where) {
  if (operation["x-untyped"]?.response !== undefined) {
    return "unknown";
  }

  const members = Object.entries(operation.responses)
    .filter(([status]) => /^\d{3}$/.test(status))
    .map(([status, response]) => {
      const body =
        response.content === undefined
          ? "undefined"
          : jsonBody(response.content, `${where}.${status}`);

      return `${status}: ${body};`;
    });

  if (members.length === 0) {
    throw new Error(`${where}: the operation states no success response.`);
  }

  return `{\n  ${indent(members.join("\n"), 1)}\n}`;
}

function requestBodyType(operation, where) {
  if (operation["x-untyped"]?.request !== undefined) {
    return "unknown";
  }

  return operation.requestBody === undefined
    ? "never"
    : jsonBody(operation.requestBody.content, `${where}.requestBody`);
}

function operationType(operation) {
  const where = operation.operationId;
  const parameters = operation.parameters ?? [];
  const members = [
    `pathParams: ${parametersType(parameters, "path", where)};`,
    `query: ${parametersType(parameters, "query", where)};`,
    `requestBody: ${requestBodyType(operation, where)};`,
    `responses: ${responsesType(operation, where)};`,
  ];

  return `{\n  ${indent(members.join("\n"), 1)}\n}`;
}

/**
 * The whole generated module for one OpenAPI document, as text.
 */
export function generate(document) {
  const schemas = Object.entries(document.components?.schemas ?? {})
    .sort(([left], [right]) => (left < right ? -1 : 1))
    .map(([name, schema]) => `${quoteKey(name)}: ${typeOf(schema, name)};`);

  const operations = [];

  for (const verbs of Object.values(document.paths ?? {})) {
    for (const operation of Object.values(verbs)) {
      operations.push([operation.operationId, operationType(operation)]);
    }
  }

  operations.sort(([left], [right]) => (left < right ? -1 : 1));

  if (schemas.length === 0 || operations.length === 0) {
    throw new Error("The document declares no schemas or no operations.");
  }

  return [
    HEADER,
    `export interface ApiSchemas {\n  ${indent(schemas.join("\n"), 1)}\n}\n`,
    `export interface ApiOperations {\n  ${indent(operations.map(([id, type]) => `${quoteKey(id)}: ${type};`).join("\n"), 1)}\n}\n`,
    "export type ApiOperationId = keyof ApiOperations;\n",
    "/** The JSON body an operation is sent; `never` when it takes none, `unknown` when the API does not type it. */",
    'export type ApiRequestBody<Id extends ApiOperationId> = ApiOperations[Id]["requestBody"];\n',
    "/** The JSON body an operation answers one status with. Not indexable for an operation the API does not type. */",
    'export type ApiResponseBody<\n  Id extends ApiOperationId,\n  Status extends keyof ApiOperations[Id]["responses"],\n> = ApiOperations[Id]["responses"][Status];',
    "",
  ].join("\n");
}

const FLAGS = new Set(["--check"]);

/**
 * The command line. Returns the exit code; every failure is one line on `error`, never a stack.
 */
export function run(
  argv,
  { document = DOCUMENT, output = OUTPUT, log = console.log, error = console.error } = {},
) {
  const unknown = argv.filter((argument) => !FLAGS.has(argument));

  if (unknown.length > 0) {
    error(`✗ unknown argument "${unknown.join('", "')}". The only flag is --check.`);

    return 2;
  }

  let generated;

  try {
    generated = generate(JSON.parse(readFileSync(document, "utf8")));
  } catch (failure) {
    error(
      `✗ ${document} could not be turned into types: ${failure.message}\n` +
        "  It is generated by 'make sf.openapi'.",
    );

    return 1;
  }

  if (!argv.includes("--check")) {
    writeFileSync(output, generated);
    log(`✓ ${path.relative(PWA_ROOT, output)} regenerated from api/openapi.json`);

    return 0;
  }

  let committed = "";

  try {
    committed = readFileSync(output, "utf8");
  } catch {
    // An absent file is a stale one.
  }

  if (committed === generated) {
    log("✓ the generated API contract matches api/openapi.json");

    return 0;
  }

  error(
    `✗ ${path.relative(PWA_ROOT, output)} does not match api/openapi.json.\n` +
      "  The file is GENERATED — never hand-edit it. Run 'make pwa.contract' and commit the result.",
  );

  return 1;
}

if (
  process.argv[1] !== undefined &&
  path.resolve(process.argv[1]) === fileURLToPath(import.meta.url)
) {
  process.exitCode = run(process.argv.slice(2));
}
