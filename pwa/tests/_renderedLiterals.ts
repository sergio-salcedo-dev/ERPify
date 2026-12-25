import ts from "typescript";

/**
 * The copy a component writes into its own source, read from the TypeScript AST. What counts as copy, and
 * what this cannot see, is documented where the rule is held: `tests/hardcoded-copy.test.ts`.
 */
const COPY_ATTRIBUTES = new Set([
  "aria-label",
  "aria-description",
  "aria-placeholder",
  "aria-roledescription",
  "aria-valuetext",
  "title",
  "placeholder",
  "alt",
  "label",
  "description",
  "children",
]);
const COPY_SUFFIX = /(?:Label|Title|Description|Message|Text|Heading|Placeholder|Hint)$/;
const LETTER = /\p{L}/u;
/** A character reference spells a symbol with letters: `&nbsp;` and `&middot;` are not copy. */
const ENTITY = /&[#\w]+;/g;
const CHOOSING_OPERATORS = new Set([
  ts.SyntaxKind.AmpersandAmpersandToken,
  ts.SyntaxKind.BarBarToken,
  ts.SyntaxKind.QuestionQuestionToken,
]);
const MAPPING = new Set(["map", "flatMap"]);
const COMPONENT_NAME = /^[A-Z]/;

export function isCopyAttribute(name: string): boolean {
  return COPY_ATTRIBUTES.has(name) || COPY_SUFFIX.test(name);
}

export interface RenderedLiteral {
  line: number;
  /** Offset of the literal in the source, for a caller that asks what encloses it. */
  start: number;
  text: string;
}

/** Written text, and where it renders: for a named constant, where the name is used. */
interface Written {
  node: ts.Node;
  literal: ts.Node;
}

export type FunctionWithBody = ts.FunctionDeclaration | ts.ArrowFunction | ts.FunctionExpression;

function isInlineFunction(node: ts.Node): node is ts.ArrowFunction | ts.FunctionExpression {
  return ts.isArrowFunction(node) || ts.isFunctionExpression(node);
}

/** The expressions a function returns, on every path, leaving out the functions declared inside it. */
export function returnedBy({ body }: FunctionWithBody): ts.Expression[] {
  if (body === undefined) return [];
  if (!ts.isBlock(body)) return [body];
  const found: ts.Expression[] = [];
  const visit = (node: ts.Node): void => {
    if (ts.isFunctionLike(node)) return;
    if (ts.isReturnStatement(node) && node.expression) found.push(node.expression);
    ts.forEachChild(node, visit);
  };
  ts.forEachChild(body, visit);
  return found;
}

function binds(name: ts.BindingName, text: string): boolean {
  if (ts.isIdentifier(name)) return name.text === text;
  return name.elements.some((element) => ts.isBindingElement(element) && binds(element.name, text));
}

/**
 * The initializer of the `const` a name stands for where it is used, from the nearest block outwards. A
 * parameter, a destructured name or a `let` hides an outer constant and holds nothing that can be read here.
 */
function constantOf(use: ts.Identifier): ts.Expression | undefined {
  for (let scope: ts.Node = use.parent; scope !== undefined; scope = scope.parent) {
    if (ts.isFunctionLike(scope)) {
      if (scope.parameters.some(({ name }) => binds(name, use.text))) return undefined;
    } else if (ts.isBlock(scope) || ts.isSourceFile(scope)) {
      for (const statement of scope.statements) {
        if (!ts.isVariableStatement(statement)) continue;
        const { flags, declarations } = statement.declarationList;
        const declared = declarations.find(({ name }) => binds(name, use.text));
        if (declared === undefined) continue;
        const readable = ts.isIdentifier(declared.name) && (flags & ts.NodeFlags.Const) !== 0;
        return readable ? declared.initializer : undefined;
      }
    }
  }
  return undefined;
}

/**
 * The literals an expression can evaluate to: through the operators that only choose, what only types or
 * groups, a template's spans, a list, what a list is mapped to, and a constant's name. `passed` holds the
 * constants already being read, so two that name each other end.
 */
function literalsOf(
  expression: ts.Expression | undefined,
  passed: ReadonlySet<ts.Expression> = new Set(),
): Written[] {
  if (expression === undefined) return [];
  const within = (inner: ts.Expression): Written[] => literalsOf(inner, passed);

  if (ts.isIdentifier(expression)) {
    const constant = constantOf(expression);
    if (constant === undefined || passed.has(constant)) return [];
    return literalsOf(constant, new Set([...passed, constant])).map(({ literal }) => ({
      node: expression,
      literal,
    }));
  }
  if (ts.isStringLiteralLike(expression)) return [{ node: expression, literal: expression }];
  if (ts.isTemplateExpression(expression)) {
    return [
      { node: expression, literal: expression },
      ...expression.templateSpans.flatMap((span) => within(span.expression)),
    ];
  }
  if (
    ts.isParenthesizedExpression(expression) ||
    ts.isAsExpression(expression) ||
    ts.isSatisfiesExpression(expression) ||
    ts.isNonNullExpression(expression)
  ) {
    return within(expression.expression);
  }
  if (ts.isConditionalExpression(expression)) {
    return [...within(expression.whenTrue), ...within(expression.whenFalse)];
  }
  if (ts.isBinaryExpression(expression) && CHOOSING_OPERATORS.has(expression.operatorToken.kind)) {
    return [...within(expression.left), ...within(expression.right)];
  }
  if (ts.isArrayLiteralExpression(expression)) return expression.elements.flatMap(within);
  if (
    ts.isCallExpression(expression) &&
    ts.isPropertyAccessExpression(expression.expression) &&
    MAPPING.has(expression.expression.name.text)
  ) {
    const [callback] = expression.arguments;
    return callback !== undefined && isInlineFunction(callback)
      ? returnedBy(callback).flatMap(within)
      : [];
  }
  return [];
}

/** What a component returns, when the node declares one: a function whose name starts with a capital. */
function returnedByComponent(node: ts.Node): ts.Expression[] {
  if (ts.isFunctionDeclaration(node) && COMPONENT_NAME.test(node.name?.text ?? "")) {
    return returnedBy(node);
  }
  return ts.isVariableDeclaration(node) &&
    ts.isIdentifier(node.name) &&
    COMPONENT_NAME.test(node.name.text) &&
    node.initializer !== undefined &&
    isInlineFunction(node.initializer)
    ? returnedBy(node.initializer)
    : [];
}

function textOf(node: ts.Node): string {
  if (ts.isTemplateExpression(node)) {
    return [node.head.text, ...node.templateSpans.map((span) => span.literal.text)].join(" ");
  }
  return ts.isStringLiteralLike(node) || ts.isJsxText(node) ? node.text : "";
}

export function renderedLiterals(file: string, source: string): RenderedLiteral[] {
  const tree = ts.createSourceFile(file, source, ts.ScriptTarget.Latest, true, ts.ScriptKind.TSX);
  const found: RenderedLiteral[] = [];
  const count = (written: readonly Written[]): void => {
    for (const { node, literal } of written) {
      const text = textOf(literal).trim();
      if (LETTER.test(text.replace(ENTITY, ""))) {
        const { line } = tree.getLineAndCharacterOfPosition(node.getStart());
        found.push({ line: line + 1, start: node.getStart(), text });
      }
    }
  };

  const visit = (node: ts.Node): void => {
    if (ts.isJsxText(node)) {
      count([{ node, literal: node }]);
    } else if (ts.isJsxExpression(node) && !ts.isJsxAttribute(node.parent)) {
      count(literalsOf(node.expression));
    } else if (ts.isJsxAttribute(node) && isCopyAttribute(node.name.getText(tree))) {
      const value = node.initializer;
      if (value !== undefined && ts.isStringLiteral(value))
        count([{ node: value, literal: value }]);
      else if (value !== undefined && ts.isJsxExpression(value))
        count(literalsOf(value.expression));
    }
    count(returnedByComponent(node).flatMap((returned) => literalsOf(returned)));
    ts.forEachChild(node, visit);
  };
  visit(tree);

  return found;
}
