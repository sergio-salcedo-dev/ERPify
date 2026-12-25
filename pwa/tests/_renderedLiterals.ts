import ts from "typescript";

/**
 * The copy a component writes into its own source, read from the TypeScript AST. What counts as copy, and
 * what this cannot see, is documented where the count is held: `tests/hardcoded-copy.test.ts`.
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

type Constants = ReadonlyMap<string, ts.Expression>;

function unwrapped(expression: ts.Expression): ts.Expression {
  return ts.isAsExpression(expression) || ts.isSatisfiesExpression(expression)
    ? unwrapped(expression.expression)
    : expression;
}

/** The strings a file names at its top level: rendering the name renders the string. */
function constantsOf(tree: ts.SourceFile): Constants {
  const found = new Map<string, ts.Expression>();
  for (const statement of tree.statements) {
    if (!ts.isVariableStatement(statement)) continue;
    if (!(statement.declarationList.flags & ts.NodeFlags.Const)) continue;
    for (const { name, initializer } of statement.declarationList.declarations) {
      if (!ts.isIdentifier(name) || initializer === undefined) continue;
      const value = unwrapped(initializer);
      if (ts.isStringLiteralLike(value) || ts.isTemplateExpression(value)) {
        found.set(name.text, value);
      }
    }
  }
  return found;
}

/** The literals an expression can evaluate to, through a constant's name and the operators that only choose. */
function literalsOf(expression: ts.Expression | undefined, constants: Constants): Written[] {
  if (expression === undefined) return [];
  if (ts.isIdentifier(expression)) {
    const literal = constants.get(expression.text);
    return literal === undefined ? [] : [{ node: expression, literal }];
  }
  if (ts.isStringLiteral(expression) || ts.isNoSubstitutionTemplateLiteral(expression)) {
    return [{ node: expression, literal: expression }];
  }
  if (ts.isTemplateExpression(expression)) return [{ node: expression, literal: expression }];
  if (ts.isParenthesizedExpression(expression)) return literalsOf(expression.expression, constants);
  if (ts.isConditionalExpression(expression)) {
    return [
      ...literalsOf(expression.whenTrue, constants),
      ...literalsOf(expression.whenFalse, constants),
    ];
  }
  if (ts.isBinaryExpression(expression) && CHOOSING_OPERATORS.has(expression.operatorToken.kind)) {
    return [...literalsOf(expression.left, constants), ...literalsOf(expression.right, constants)];
  }
  return [];
}

function textOf(node: ts.Node): string {
  if (ts.isTemplateExpression(node)) {
    return [node.head.text, ...node.templateSpans.map((span) => span.literal.text)].join(" ");
  }
  return ts.isStringLiteral(node) || ts.isNoSubstitutionTemplateLiteral(node) || ts.isJsxText(node)
    ? node.text
    : "";
}

export function renderedLiterals(file: string, source: string): RenderedLiteral[] {
  const tree = ts.createSourceFile(file, source, ts.ScriptTarget.Latest, true, ts.ScriptKind.TSX);
  const found: RenderedLiteral[] = [];
  const constants = constantsOf(tree);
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
      count(literalsOf(node.expression, constants));
    } else if (ts.isJsxAttribute(node) && isCopyAttribute(node.name.getText(tree))) {
      const value = node.initializer;
      if (value !== undefined && ts.isStringLiteral(value))
        count([{ node: value, literal: value }]);
      else if (value !== undefined && ts.isJsxExpression(value))
        count(literalsOf(value.expression, constants));
    }
    ts.forEachChild(node, visit);
  };
  visit(tree);

  return found;
}
