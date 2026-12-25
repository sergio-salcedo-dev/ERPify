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

const ENDPOINTS = "src/context/shared/http-client/infrastructure/ApiEndpoints.ts";

const OBJECT = ts.TypeFlags.Object | ts.TypeFlags.Intersection;

/** A type that is only known once a generic is called: a parameter, an indexed access, an unresolved conditional. */
const TYPE_PARAMETER =
  ts.TypeFlags.TypeParameter | ts.TypeFlags.IndexedAccess | ts.TypeFlags.Conditional;

const ALTERNATIVES: ReadonlySet<ts.SyntaxKind> = new Set([
  ts.SyntaxKind.BarBarToken,
  ts.SyntaxKind.QuestionQuestionToken,
]);

/** What stands in for a path parameter when an endpoint builder is called. */
const PARAMETER = "x";

export interface OpenApiPaths {
  readonly paths: Readonly<Record<string, Readonly<Record<string, OpenApiOperation>>>>;
}

interface OpenApiOperation {
  readonly operationId?: string;
  /** Why the API types neither facet. A request reason that spells a JSON object is the only one with a body. */
  readonly "x-untyped"?: { readonly request?: string };
}

interface Operation {
  readonly requestBody: ts.Type;
  readonly responses: ts.Type;
  /** The API reads a JSON body it does not type, and its registered reason writes that body out. */
  readonly describesJsonBody: boolean;
}

export interface WireCall {
  readonly file: string;
  readonly line: number;
  readonly verb: string;
  /** The operations the URL may name; none when it reaches the call through a variable. */
  readonly operationIds: readonly string[];
  readonly violations: readonly string[];
}

/**
 * Compiles the adapters and reads, through the type checker, what each call on the `HttpClient` port sends and
 * reads. `virtual` adds in-memory files to the program, so the rule can be shown a call it must refuse.
 */
export class WireTypes {
  private readonly checker: ts.TypeChecker;

  private readonly program: ts.Program;

  private readonly port: ts.InterfaceDeclaration;

  private readonly operations: ReadonlyMap<string, Operation>;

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
    this.port = this.interfaceIn(HTTP_CLIENT, "HttpClient");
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

  /** Every endpoint the URL may be is judged: a conditional one names two operations, and the types answer to both. */
  private read(source: ts.SourceFile, call: ts.CallExpression, verb: string): WireCall {
    const endpoints = call.arguments[0] ? this.endpointsIn(call.arguments[0]) : [null];
    const operationIds: string[] = [];
    const violations = new Set<string>();

    for (const endpoint of endpoints) {
      const operationId =
        endpoint === null ? null : this.operationAt(endpoint, METHOD_OF_VERB[verb]);
      const operation = operationId === null ? undefined : this.operations.get(operationId);

      if (endpoint !== null && (operation === undefined || operationId === null)) {
        violations.add(`${verb} ${endpoint} is no operation of the generated contract`);
        continue;
      }
      if (operationId !== null) operationIds.push(operationId);
      if (verb === "delete") continue;
      const found = [
        ...(verb === "get" || verb === "putRaw" ? [] : this.requestViolations(call, operation)),
        ...this.responseViolations(call, operation?.responses),
      ];
      found.forEach((violation) => violations.add(violation));
    }

    return {
      file: path.relative(this.root, source.fileName),
      line: source.getLineAndCharacterOfPosition(call.getStart(source)).line + 1,
      verb,
      operationIds,
      violations: [...violations],
    };
  }

  /** The body's type is the call's own type argument: the port accepts any, so nothing else compares it. */
  private requestViolations(call: ts.CallExpression, operation: Operation | undefined): string[] {
    const parameter = this.checker.getResolvedSignature(call)?.parameters[1];
    if (parameter === undefined) return ["the body's type could not be read"];
    const sent = this.checker.getTypeOfSymbolAtLocation(parameter, call);
    const sendsNothing = (sent.flags & ts.TypeFlags.Undefined) !== 0;

    if (operation === undefined) {
      return sendsNothing ? [] : this.shapeViolations(sent, null, "request");
    }
    if (isUnstated(operation.requestBody)) {
      return sendsNothing || operation.describesJsonBody
        ? []
        : ["request: a body, which the operation does not read"];
    }

    const found = this.shapeViolations(sent, [operation.requestBody], "request");
    if (found.length > 0) return found;
    return this.checker.isTypeAssignableTo(sent, operation.requestBody)
      ? []
      : [
          `request: ${this.checker.typeToString(sent)} is not what the operation takes (${this.checker.typeToString(operation.requestBody)})`,
        ];
  }

  private responseViolations(call: ts.CallExpression, responses: ts.Type | undefined): string[] {
    const answered = this.checker.getAwaitedType(this.checker.getTypeAtLocation(call));
    if (answered === undefined) return ["the answer's type could not be read"];
    if (answered.flags & (ts.TypeFlags.Void | ts.TypeFlags.Undefined | ts.TypeFlags.Unknown)) {
      return [];
    }
    if (responses === undefined) return this.shapeViolations(answered, null, "response");
    if (isUnstated(responses)) return [];

    const bodies = this.checker
      .getPropertiesOfType(responses)
      .map((status) => this.checker.getTypeOfSymbol(status));
    return this.shapeViolations(answered, bodies, "response");
  }

  /**
   * What an adapter names at one position against what the contract states there (`null` when the operation is not
   * known). An object is compared member by member, an array by its elements, and a value must be one the
   * contract's own type admits — so neither `never`, which is what a narrowing leaves once the contract no longer
   * overlaps it, nor a type parameter, which names nothing until somebody calls the helper around it.
   */
  private shapeViolations(
    named: ts.Type,
    contract: readonly ts.Type[] | null,
    at: string,
  ): string[] {
    if (named.flags & ts.TypeFlags.Any) return [`${at}: any, which states nothing`];
    if (named.flags & ts.TypeFlags.Never) return [`${at}: never, which no answer satisfies`];
    if (named.flags & TYPE_PARAMETER) {
      return [`${at}: a type parameter, which states nothing at this call`];
    }

    const stated = contract?.flatMap((type) => (type.isUnion() ? type.types : [type])) ?? null;
    if (stated?.some(isUnstated)) return [];
    const parts = named.isUnion() ? named.types : [named];
    return parts.flatMap((part) => {
      const elements = this.elementsOf(part);
      if (elements !== null) return this.arrayViolations(elements, stated, at);
      if (part.flags & OBJECT) return this.objectViolations(part, stated, at);
      return this.valueViolations(part, stated, at);
    });
  }

  private arrayViolations(
    elements: readonly ts.Type[],
    stated: readonly ts.Type[] | null,
    at: string,
  ): string[] {
    const lists = stated?.flatMap((type) => this.elementsOf(type) ?? []) ?? null;
    if (lists?.length === 0) return [`${at}: a list, where the operation states none`];
    return elements.flatMap((element) => this.shapeViolations(element, lists, `${at}[]`));
  }

  /** A member holding a value must also be DECLARED by the generated module; one that only nests others may not be. */
  private objectViolations(
    named: ts.Type,
    stated: readonly ts.Type[] | null,
    at: string,
  ): string[] {
    const shapes =
      stated?.filter((type) => type.flags & OBJECT && this.elementsOf(type) === null) ?? null;
    if (shapes?.length === 0) return [`${at}: an object, where the operation states none`];
    const open = shapes?.flatMap((shape) => shape.getStringIndexType() ?? []) ?? [];
    if (open.some(isUnstated)) return [];

    const violations: string[] = [];
    const index = named.getStringIndexType() ?? named.getNumberIndexType();
    if (index !== undefined) {
      violations.push(
        ...(shapes !== null && open.length === 0
          ? [`${at}: an index signature the operation does not state`]
          : this.shapeViolations(index, shapes === null ? null : open, `${at}[*]`)),
      );
    }

    for (const member of this.checker.getPropertiesOfType(named)) {
      const where = `${at}.${member.name}`;
      const type = this.checker.getTypeOfSymbol(member);
      const counterparts = shapes?.flatMap((shape) => shape.getProperty(member.name) ?? []);

      if (counterparts?.length === 0 && open.length === 0) {
        violations.push(`${where}: not a member the operation states`);
        continue;
      }
      if (!this.nests(type) && !isGenerated(member)) {
        violations.push(`${where}: written by hand instead of taken from the generated contract`);
        continue;
      }
      const deeper = counterparts?.map((symbol) => this.checker.getTypeOfSymbol(symbol));
      violations.push(
        ...this.shapeViolations(type, deeper === undefined ? null : [...deeper, ...open], where),
      );
    }

    return violations;
  }

  /** `undefined` is how an adapter says it tolerates an absence, which narrows nothing it reads. */
  private valueViolations(named: ts.Type, stated: readonly ts.Type[] | null, at: string): string[] {
    if (stated === null || named.flags & (ts.TypeFlags.Undefined | ts.TypeFlags.Unknown)) return [];
    return stated.some((type) => this.checker.isTypeAssignableTo(named, type))
      ? []
      : [
          `${at}: ${this.checker.typeToString(named)}, where the operation states ${stated.map((type) => this.checker.typeToString(type)).join(" | ")}`,
        ];
  }

  /** What a list holds, or `null` for a type that is no list. An intersection of lists holds what each does. */
  private elementsOf(type: ts.Type): readonly ts.Type[] | null {
    if (type.isIntersection()) {
      const lists = type.types.flatMap((part) => this.elementsOf(part) ?? []);
      return lists.length > 0 ? lists : null;
    }
    return this.checker.isArrayType(type) || this.checker.isTupleType(type)
      ? this.checker.getTypeArguments(type as ts.TypeReference)
      : null;
  }

  /** Whether an object shape sits anywhere in a type, through unions and list elements. */
  private nests(type: ts.Type): boolean {
    if (type.isUnion()) return type.types.some((part) => this.nests(part));
    const elements = this.elementsOf(type);
    if (elements !== null) return elements.some((element) => this.nests(element));
    return (type.flags & OBJECT) !== 0;
  }

  /**
   * The transport verb a call reaches, however it is spelled: the callee is a method the port declares (through
   * `Pick`, a destructured or an indexed member), or a member of a class that implements the port.
   */
  private verbOf(call: ts.CallExpression): string | null {
    const callee = call.expression;
    const declared = this.checker.getTypeAtLocation(callee).symbol;
    if (declared?.declarations?.some((node) => node.parent === this.port)) {
      return Object.hasOwn(METHOD_OF_VERB, declared.name) ? declared.name : null;
    }

    const verb = memberName(callee);
    if (verb === null || !Object.hasOwn(METHOD_OF_VERB, verb)) return null;
    const { expression } = callee as ts.PropertyAccessExpression | ts.ElementAccessExpression;
    const receiver = this.checker.getNonNullableType(this.checker.getTypeAtLocation(expression));
    if (receiver.flags & ts.TypeFlags.Any) return null;
    return this.checker.isTypeAssignableTo(receiver, this.checker.getTypeAtLocation(this.port))
      ? verb
      : null;
  }

  /** The paths a URL expression may evaluate to; `null` stands for one that names no endpoint. */
  private endpointsIn(url: ts.Node): (string | null)[] {
    if (ts.isConditionalExpression(url)) {
      return [...this.endpointsIn(url.whenTrue), ...this.endpointsIn(url.whenFalse)];
    }
    if (ts.isBinaryExpression(url) && ALTERNATIVES.has(url.operatorToken.kind)) {
      return [...this.endpointsIn(url.left), ...this.endpointsIn(url.right)];
    }

    if (ts.isExpression(url)) {
      const keys = this.endpointKeys(url);
      if (keys !== null) {
        const value = keys.reduce<unknown>(
          (branch, key) => (branch as Record<string, unknown>)[key],
          API_ENDPOINTS,
        );
        return [
          typeof value === "function"
            ? String((value as (...parameters: string[]) => string)(PARAMETER, PARAMETER))
            : String(value),
        ];
      }
      const initializer = ts.isIdentifier(url) ? this.constantOf(url)?.initializer : undefined;
      if (initializer !== undefined) return this.endpointsIn(initializer);
    }

    return (
      ts.forEachChild(url, (child) => {
        const found = this.endpointsIn(child);
        return found.some((endpoint) => endpoint !== null) ? found : undefined;
      }) ?? [null]
    );
  }

  /** The keys an expression reads off `API_ENDPOINTS`, through a destructuring or a constant holding a branch of it. */
  private endpointKeys(node: ts.Expression): string[] | null {
    const name = memberName(node);
    if (name !== null) {
      const { expression } = node as ts.PropertyAccessExpression | ts.ElementAccessExpression;
      const branch = this.endpointKeys(expression);
      return branch === null ? null : [...branch, name];
    }
    if (!ts.isIdentifier(node)) return null;

    const symbol = this.checker.getSymbolAtLocation(node);
    if (symbol === undefined) return null;
    const original =
      symbol.flags & ts.SymbolFlags.Alias ? this.checker.getAliasedSymbol(symbol) : symbol;
    if (
      original.name === "API_ENDPOINTS" &&
      original.valueDeclaration?.getSourceFile().fileName === path.join(this.root, ENDPOINTS)
    ) {
      return [];
    }

    const keys: string[] = [];
    let declaration: ts.Node | undefined = original.valueDeclaration;
    while (declaration !== undefined && ts.isBindingElement(declaration)) {
      keys.unshift((declaration.propertyName ?? declaration.name).getText());
      declaration = declaration.parent.parent;
    }
    if (
      declaration === undefined ||
      !ts.isVariableDeclaration(declaration) ||
      !isConstant(declaration)
    ) {
      return null;
    }
    const branch =
      declaration.initializer === undefined ? null : this.endpointKeys(declaration.initializer);
    return branch === null ? null : [...branch, ...keys];
  }

  private constantOf(node: ts.Identifier): ts.VariableDeclaration | undefined {
    const declaration = this.checker.getSymbolAtLocation(node)?.valueDeclaration;
    return declaration !== undefined &&
      ts.isVariableDeclaration(declaration) &&
      isConstant(declaration)
      ? declaration
      : undefined;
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

  private interfaceIn(file: string, name: string): ts.InterfaceDeclaration {
    const declaration = this.program
      .getSourceFile(path.join(this.root, file))
      ?.statements.find(
        (statement): statement is ts.InterfaceDeclaration =>
          ts.isInterfaceDeclaration(statement) && statement.name.text === name,
      );
    if (declaration === undefined) throw new Error(`${file} declares no ${name}`);
    return declaration;
  }

  private readOperations(): ReadonlyMap<string, Operation> {
    const declaration = this.interfaceIn(GENERATED, "ApiOperations");
    const describingJson = new Set(
      Object.values(this.document.paths)
        .flatMap((methods) => Object.values(methods))
        .filter((operation) => operation["x-untyped"]?.request?.startsWith("`{"))
        .map(({ operationId }) => operationId),
    );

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
            {
              requestBody: facet("requestBody"),
              responses: facet("responses"),
              describesJsonBody: describingJson.has(operation.name),
            },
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

/** The member an access names, spelled with a dot or as a literal index. */
function memberName(node: ts.Node): string | null {
  if (ts.isPropertyAccessExpression(node)) return node.name.text;
  return ts.isElementAccessExpression(node) && ts.isStringLiteralLike(node.argumentExpression)
    ? node.argumentExpression.text
    : null;
}

function isConstant(declaration: ts.VariableDeclaration): boolean {
  return (ts.getCombinedNodeFlags(declaration) & ts.NodeFlags.Const) !== 0;
}
