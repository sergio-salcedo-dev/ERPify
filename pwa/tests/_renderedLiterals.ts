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

/** The literals an expression can evaluate to, through the operators that only choose between values. */
function literalsOf(expression: ts.Expression | undefined): ts.Node[] {
  if (expression === undefined) return [];
  if (ts.isStringLiteral(expression) || ts.isNoSubstitutionTemplateLiteral(expression)) {
    return [expression];
  }
  if (ts.isTemplateExpression(expression)) return [expression];
  if (ts.isParenthesizedExpression(expression)) return literalsOf(expression.expression);
  if (ts.isConditionalExpression(expression)) {
    return [...literalsOf(expression.whenTrue), ...literalsOf(expression.whenFalse)];
  }
  if (ts.isBinaryExpression(expression) && CHOOSING_OPERATORS.has(expression.operatorToken.kind)) {
    return [...literalsOf(expression.left), ...literalsOf(expression.right)];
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
  const count = (nodes: readonly ts.Node[]): void => {
    for (const node of nodes) {
      const text = textOf(node).trim();
      if (LETTER.test(text.replace(ENTITY, ""))) {
        const { line } = tree.getLineAndCharacterOfPosition(node.getStart());
        found.push({ line: line + 1, start: node.getStart(), text });
      }
    }
  };

  const visit = (node: ts.Node): void => {
    if (ts.isJsxText(node)) {
      count([node]);
    } else if (ts.isJsxExpression(node) && !ts.isJsxAttribute(node.parent)) {
      count(literalsOf(node.expression));
    } else if (ts.isJsxAttribute(node) && isCopyAttribute(node.name.getText(tree))) {
      const value = node.initializer;
      if (value !== undefined && ts.isStringLiteral(value)) count([value]);
      else if (value !== undefined && ts.isJsxExpression(value))
        count(literalsOf(value.expression));
    }
    ts.forEachChild(node, visit);
  };
  visit(tree);

  return found;
}
