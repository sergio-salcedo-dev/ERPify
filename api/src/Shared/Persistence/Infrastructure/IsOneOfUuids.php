<?php

declare(strict_types=1);

namespace Erpify\Shared\Persistence\Infrastructure;

use Doctrine\ORM\Query\AST\Functions\FunctionNode;
use Doctrine\ORM\Query\AST\Node;
use Doctrine\ORM\Query\Parser;
use Doctrine\ORM\Query\SqlWalker;
use Doctrine\ORM\Query\TokenType;
use Override;

/**
 * `IS_ONE_OF_UUIDS(u.id, :ids) = true` in DQL, over one parameter that {@see UuidArray} writes. DQL compares the answer
 * of a function, and PostgreSQL drops the comparison with `true` before it plans, so the index of the column serves it
 * as it serves an `IN`.
 */
final class IsOneOfUuids extends FunctionNode
{
    public const string NAME = 'IS_ONE_OF_UUIDS';

    /** @var list<Node> the column and the parameter, in the order they are written */
    private array $operands = [];

    #[Override]
    public function parse(Parser $parser): void
    {
        $parser->match(TokenType::T_IDENTIFIER);
        $parser->match(TokenType::T_OPEN_PARENTHESIS);
        $column = $parser->SingleValuedPathExpression();
        $parser->match(TokenType::T_COMMA);
        $this->operands = [$column, $parser->InputParameter()];
        $parser->match(TokenType::T_CLOSE_PARENTHESIS);
    }

    #[Override]
    public function getSql(SqlWalker $sqlWalker): string
    {
        return \vsprintf('(%s = ANY(CAST(%s AS uuid[])))', \array_map(
            static fn (Node $operand): string => $operand->dispatch($sqlWalker),
            $this->operands,
        ));
    }
}
