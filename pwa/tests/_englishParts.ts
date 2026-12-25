import ts from "typescript";
import { renderedLiterals } from "./_renderedLiterals";

type Component = ts.FunctionDeclaration | ts.ArrowFunction | ts.FunctionExpression;

function parse(source: string): ts.SourceFile {
  return ts.createSourceFile("f.tsx", source, ts.ScriptTarget.Latest, true, ts.ScriptKind.TSX);
}

function openingOf(node: ts.Node): ts.JsxOpeningLikeElement | null {
  if (ts.isJsxElement(node)) return node.openingElement;
  return ts.isJsxSelfClosingElement(node) ? node : null;
}

function isEnglish(opening: ts.JsxOpeningLikeElement): boolean {
  return opening.attributes.properties.some(
    (attribute) =>
      ts.isJsxAttribute(attribute) &&
      attribute.name.getText() === "lang" &&
      attribute.initializer !== undefined &&
      ts.isStringLiteral(attribute.initializer) &&
      attribute.initializer.text === "en",
  );
}

/** The values an expression can take, through the operators that only choose between them. */
function outcomes(expression: ts.Expression): ts.Expression[] {
  if (ts.isParenthesizedExpression(expression)) return outcomes(expression.expression);
  if (ts.isConditionalExpression(expression)) {
    return [...outcomes(expression.whenTrue), ...outcomes(expression.whenFalse)];
  }
  if (
    ts.isBinaryExpression(expression) &&
    expression.operatorToken.kind === ts.SyntaxKind.AmpersandAmpersandToken
  ) {
    return outcomes(expression.right);
  }
  return [expression];
}

/** What a component returns, on every path, leaving out the functions declared inside it. */
function returnedBy(component: Component): ts.Expression[] {
  const { body } = component;
  if (body === undefined) return [];
  if (!ts.isBlock(body)) return outcomes(body);
  const found: ts.Expression[] = [];
  const visit = (node: ts.Node): void => {
    if (ts.isFunctionLike(node)) return;
    if (ts.isReturnStatement(node) && node.expression) found.push(...outcomes(node.expression));
    ts.forEachChild(node, visit);
  };
  ts.forEachChild(body, visit);
  return found;
}

/** Whether everything a component draws hangs from an element that declares English. */
function rootIsEnglish(component: Component): boolean {
  const drawn = returnedBy(component).filter((value) => value.kind !== ts.SyntaxKind.NullKeyword);
  return (
    drawn.length > 0 &&
    drawn.every((value) => {
      const opening = openingOf(value);
      return opening !== null && isEnglish(opening);
    })
  );
}

/** The components a file declares at its top level, by the name its own JSX uses them under. */
function componentsOf(tree: ts.SourceFile): Map<string, Component> {
  const found = new Map<string, Component>();
  for (const statement of tree.statements) {
    if (ts.isFunctionDeclaration(statement) && statement.name) {
      found.set(statement.name.text, statement);
    } else if (ts.isVariableStatement(statement)) {
      for (const { name, initializer } of statement.declarationList.declarations) {
        if (!ts.isIdentifier(name) || !initializer) continue;
        if (ts.isArrowFunction(initializer) || ts.isFunctionExpression(initializer)) {
          found.set(name.text, initializer);
        }
      }
    }
  }
  return found;
}

/** The literals of a file that no `lang="en"` of the same file encloses, however they are composed there. */
export function undeclaredLiterals(source: string): string[] {
  const tree = parse(source);
  const components = componentsOf(tree);

  const usesOf = (name: string): ts.Node[] => {
    const found: ts.Node[] = [];
    const visit = (node: ts.Node): void => {
      if (openingOf(node)?.tagName.getText() === name) found.push(node);
      ts.forEachChild(node, visit);
    };
    visit(tree);
    return found;
  };

  const covered = (from: ts.Node, passed: ReadonlySet<string>): boolean => {
    for (let node = from; !ts.isSourceFile(node); node = node.parent) {
      const opening = openingOf(node);
      if (opening !== null) {
        const frame = components.get(opening.tagName.getText());
        if (isEnglish(opening) || (frame !== undefined && rootIsEnglish(frame))) return true;
      }
      for (const [name, component] of components) {
        if (component !== node) continue;
        const uses = passed.has(name) ? [] : usesOf(name);
        return uses.length > 0 && uses.every((use) => covered(use, new Set([...passed, name])));
      }
    }
    return false;
  };

  return renderedLiterals("f.tsx", source)
    .filter(({ start }) => {
      let node: ts.Node = tree;
      for (;;) {
        const inner = ts.forEachChild(node, (child) =>
          child.getStart() <= start && start < child.end ? child : undefined,
        );
        if (inner === undefined) return !covered(node, new Set());
        node = inner;
      }
    })
    .map(({ text }) => text);
}

function defaultExport(source: string): Component | null {
  const tree = parse(source);
  for (const statement of tree.statements) {
    if (
      ts.isFunctionDeclaration(statement) &&
      statement.modifiers?.some((modifier) => modifier.kind === ts.SyntaxKind.DefaultKeyword)
    ) {
      return statement;
    }
    if (ts.isExportAssignment(statement) && ts.isIdentifier(statement.expression)) {
      return componentsOf(tree).get(statement.expression.text) ?? null;
    }
  }
  return null;
}

/** Whether a file's default export declares English on everything it draws. */
export function declaresAtRoot(source: string): boolean {
  const component = defaultExport(source);
  return component !== null && rootIsEnglish(component);
}
