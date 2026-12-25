import path from "node:path";
import ts from "typescript";
import { API_ENDPOINTS } from "@/context/shared/http-client/infrastructure/ApiEndpoints";

/** The transport's verbs as HTTP methods. Every call through the port is one of these. */
const METHOD_OF_VERB: Readonly<Record<string, string>> = {
  get: "get",
  post: "post",
  put: "put",
  putRaw: "put",
  patch: "patch",
  delete: "delete",
};

const HTTP_CLIENT = "src/context/shared/http-client/domain/HttpClient.ts";
const GENERATED = "src/context/shared/http-client/infrastructure/apiContract.generated.ts";

/** What stands in for a path parameter when an endpoint builder is called. */
const PARAMETER = "x";

export interface OpenApiPaths {
  readonly paths: Readonly<Record<string, Readonly<Record<string, { operationId?: string }>>>>;
}

export interface WireCall {
  readonly file: string;
  readonly line: number;
  readonly verb: string;
  /** The operation the URL names, or `null` when the URL reaches the call through a variable. */
  readonly operationId: string | null;
  readonly violations: readonly string[];
}

/**
 * Compiles the adapters and reads, through the type checker, what each call on the `HttpClient` port sends and
 * reads. `virtual` adds in-memory files to the program, so the rule can be shown a call it must refuse.
 */
export class WireTypes {
  private readonly checker: ts.TypeChecker;

  private readonly program: ts.Program;

  private readonly operations: ReadonlyMap<string, { requestBody: ts.Type; responses: ts.Type }>;

  constructor(
    private readonly root: string,
    private readonly document: OpenApiPaths,
    virtual: Readonly<Record<string, string>> = {},
  ) {
    const configPath = path.join(root, "tsconfig.json");
    const config = ts.parseJsonConfigFileContent(
      ts.readConfigFile(configPath, ts.sys.readFile).config,
      ts.sys,
      root,
    );
    const options: ts.CompilerOptions = { ...config.options, incremental: false, noEmit: true };
    const added = new Map(
      Object.entries(virtual).map(([file, text]) => [path.join(root, file), text]),
    );
    const host = ts.createCompilerHost(options);
    const { fileExists, readFile, getSourceFile } = host;
    host.fileExists = (file) => added.has(file) || fileExists(file);
    host.readFile = (file) => added.get(file) ?? readFile(file);
    host.getSourceFile = (file, languageVersion, ...rest) => {
      const text = added.get(file);
      return text === undefined
        ? getSourceFile(file, languageVersion, ...rest)
        : ts.createSourceFile(file, text, languageVersion, true);
    };
    const src = path.join(root, "src") + path.sep;
    this.program = ts.createProgram(
      [...config.fileNames.filter((file) => file.startsWith(src)), ...added.keys()],
      options,
      host,
    );
    this.checker = this.program.getTypeChecker();
    this.operations = this.readOperations();
  }

  calls(): WireCall[] {
    const src = path.join(this.root, "src") + path.sep;
    const found: WireCall[] = [];

    for (const source of this.program.getSourceFiles()) {
      if (!source.fileName.startsWith(src)) continue;
      const visit = (node: ts.Node): void => {
        const verb = ts.isCallExpression(node) ? this.verbOf(node) : null;
        if (verb !== null) found.push(this.read(source, node as ts.CallExpression, verb));
        ts.forEachChild(node, visit);
      };
      visit(source);
    }

    return found;
  }

  private read(source: ts.SourceFile, call: ts.CallExpression, verb: string): WireCall {
    const endpoint = call.arguments[0] ? endpointIn(call.arguments[0]) : null;
    const operationId = endpoint === null ? null : this.operationAt(endpoint, METHOD_OF_VERB[verb]);
    const operation = operationId === null ? undefined : this.operations.get(operationId);
    const violations: string[] = [];

    if (endpoint !== null && operation === undefined) {
      violations.push(`${verb} ${endpoint} is no operation of the generated contract`);
    } else if (verb !== "delete") {
      if (verb !== "get" && verb !== "putRaw") {
        violations.push(...this.requestViolations(call, operation?.requestBody));
      }
      violations.push(...this.responseViolations(call, operation?.responses));
    }

    return {
      file: path.relative(this.root, source.fileName),
      line: source.getLineAndCharacterOfPosition(call.getStart(source)).line + 1,
      verb,
      operationId,
      violations,
    };
  }

  /** The body's type is the call's own type argument: the port accepts any, so nothing else compares it. */
  private requestViolations(call: ts.CallExpression, contract: ts.Type | undefined): string[] {
    const parameter = this.checker.getResolvedSignature(call)?.parameters[1];
    if (parameter === undefined) return ["the body's type could not be read"];
    if (contract !== undefined && isUnstated(contract)) return [];
    const sent = this.checker.getTypeOfSymbolAtLocation(parameter, call);

    if (contract === undefined) {
      return sent.flags & ts.TypeFlags.Undefined
        ? []
        : this.memberViolations(sent, null, "request");
    }

    const members = this.memberViolations(sent, [contract], "request");
    if (members.length > 0) return members;
    return this.checker.isTypeAssignableTo(sent, contract)
      ? []
      : [
          `request: ${this.checker.typeToString(sent)} is not what the operation takes (${this.checker.typeToString(contract)})`,
        ];
  }

  private responseViolations(call: ts.CallExpression, responses: ts.Type | undefined): string[] {
    const answered = this.checker.getAwaitedType(this.checker.getTypeAtLocation(call));
    if (answered === undefined) return ["the answer's type could not be read"];
    if (answered.flags & (ts.TypeFlags.Void | ts.TypeFlags.Undefined | ts.TypeFlags.Unknown)) {
      return [];
    }
    if (responses === undefined) return this.memberViolations(answered, null, "response");
    if (isUnstated(responses)) return [];

    const bodies = this.checker
      .getPropertiesOfType(responses)
      .map((status) => this.checker.getTypeOfSymbol(status));
    return this.memberViolations(answered, bodies, "response");
  }

  /**
   * Every member the adapter names must be one the contract states at that position, and a member holding a value
   * — not one that only nests others, which an adapter may write to re-wrap a narrowed row — must be declared by
   * the generated module. `Pick`, `Omit`, `Partial` and an intersection keep that declaration; a restated
   * interface has none.
   */
  private memberViolations(
    named: ts.Type,
    contract: readonly ts.Type[] | null,
    where: string,
  ): string[] {
    if (named.flags & ts.TypeFlags.Any) return [`${where}: any, which states nothing`];
    const stated = contract?.flatMap((type) => this.objectsIn(type)) ?? null;
    if (stated?.some((type) => type.getStringIndexType() !== undefined)) return [];
    const violations = new Set<string>();

    for (const type of this.objectsIn(named)) {
      for (const member of this.checker.getPropertiesOfType(type)) {
        const at = `${where}.${member.name}`;
        const memberType = this.checker.getTypeOfSymbol(member);
        const nested = this.objectsIn(memberType).length > 0;
        const counterparts = stated?.flatMap((shape) => shape.getProperty(member.name) ?? []);

        if (counterparts?.length === 0) {
          violations.add(`${at}: not a member the operation states`);
        } else if (nested) {
          const deeper = counterparts?.map((symbol) => this.checker.getTypeOfSymbol(symbol));
          this.memberViolations(memberType, deeper ?? null, at).forEach((found) =>
            violations.add(found),
          );
        } else if (!isGenerated(member)) {
          violations.add(`${at}: written by hand instead of taken from the generated contract`);
        }
      }
    }

    return [...violations];
  }

  /** The object shapes a type holds: through unions and array elements, leaving scalars out. */
  private objectsIn(type: ts.Type): ts.Type[] {
    if (type.isUnion()) return type.types.flatMap((part) => this.objectsIn(part));
    if (this.checker.isArrayType(type) || this.checker.isTupleType(type)) {
      return this.checker
        .getTypeArguments(type as ts.TypeReference)
        .flatMap((element) => this.objectsIn(element));
    }
    return type.flags & (ts.TypeFlags.Object | ts.TypeFlags.Intersection) ? [type] : [];
  }

  private verbOf(call: ts.CallExpression): string | null {
    if (!ts.isPropertyAccessExpression(call.expression)) return null;
    const verb = call.expression.name.text;
    if (!Object.hasOwn(METHOD_OF_VERB, verb)) return null;
    const receiver = this.checker.getNonNullableType(
      this.checker.getTypeAtLocation(call.expression.expression),
    );
    const isPort = receiver.symbol?.declarations?.some(
      (declaration) =>
        ts.isInterfaceDeclaration(declaration) &&
        declaration.name.text === "HttpClient" &&
        declaration.getSourceFile().fileName === path.join(this.root, HTTP_CLIENT),
    );
    return isPort ? verb : null;
  }

  private operationAt(url: string, method: string): string | null {
    const { paths } = this.document;
    const template = Object.hasOwn(paths, url)
      ? url
      : Object.keys(paths).find(
          (candidate) =>
            Object.hasOwn(paths[candidate], method) &&
            new RegExp(`^${candidate.replaceAll(/\{\w+\}/g, "[^/]+")}$`).test(url),
        );
    return (template === undefined ? undefined : paths[template][method]?.operationId) ?? null;
  }

  private readOperations(): ReadonlyMap<string, { requestBody: ts.Type; responses: ts.Type }> {
    const source = this.program.getSourceFile(path.join(this.root, GENERATED));
    const declaration = source?.statements.find(
      (statement): statement is ts.InterfaceDeclaration =>
        ts.isInterfaceDeclaration(statement) && statement.name.text === "ApiOperations",
    );
    if (declaration === undefined) throw new Error(`${GENERATED} declares no ApiOperations`);

    return new Map(
      this.checker
        .getPropertiesOfType(this.checker.getTypeAtLocation(declaration))
        .map((operation) => {
          const shape = this.checker.getTypeOfSymbol(operation);
          const facet = (name: string): ts.Type => {
            const symbol = shape.getProperty(name);
            if (symbol === undefined) throw new Error(`${operation.name} states no ${name}`);
            return this.checker.getTypeOfSymbol(symbol);
          };
          return [
            operation.name,
            { requestBody: facet("requestBody"), responses: facet("responses") },
          ];
        }),
    );
  }
}

/** `unknown` is how the generated module writes a facet the API does not type. */
function isUnstated(type: ts.Type): boolean {
  return (type.flags & ts.TypeFlags.Unknown) !== 0;
}

function isGenerated(member: ts.Symbol): boolean {
  return (
    member.declarations?.some((declaration) =>
      declaration.getSourceFile().fileName.endsWith(GENERATED),
    ) ?? false
  );
}

/** The path the first `API_ENDPOINTS.…` read inside a URL expression evaluates to. */
function endpointIn(url: ts.Expression): string | null {
  const keys: string[] = [];
  let node: ts.Expression = url;
  while (ts.isPropertyAccessExpression(node)) {
    keys.unshift(node.name.text);
    node = node.expression;
  }

  if (keys.length > 0 && ts.isIdentifier(node) && node.text === "API_ENDPOINTS") {
    const value = keys.reduce<unknown>(
      (branch, key) => (branch as Record<string, unknown>)[key],
      API_ENDPOINTS,
    );
    return typeof value === "function"
      ? String((value as (...parameters: string[]) => string)(PARAMETER, PARAMETER))
      : String(value);
  }

  return (
    ts.forEachChild(url, (child) =>
      ts.isExpression(child) || ts.isTemplateSpan(child)
        ? (endpointIn(child as ts.Expression) ?? undefined)
        : undefined,
    ) ?? null
  );
}
