<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Backoffice\Audit;

use Doctrine\DBAL\Connection;

/**
 * One query as a repository handed it to its connection: the text, the bound values and their types.
 *
 * @phpstan-import-type WrapperParameterTypeArray from Connection
 */
final readonly class RecordedStatement
{
    /**
     * @param list<mixed>|array<string, mixed> $params
     * @param WrapperParameterTypeArray        $types
     */
    public function __construct(
        public string $sql,
        public array $params,
        public array $types,
    ) {
    }
}
