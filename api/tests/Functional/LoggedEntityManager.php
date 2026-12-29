<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Logging\Middleware;
use Doctrine\ORM\EntityManager;
use Erpify\Shared\Tenancy\Infrastructure\Dbal\RowSecurityMiddleware;
use Erpify\Shared\Tenancy\Infrastructure\Dbal\RowSecurityOrganization;
use RuntimeException;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\ErrorHandler\BufferingLogger;

/**
 * An entity manager over a connection of its own that logs each statement, so a test can explain the very statement a
 * repository sent rather than a copy of it. It connects as the application, so the policies hold it.
 */
final readonly class LoggedEntityManager
{
    public Connection $connection;

    public EntityManager $manager;

    private BufferingLogger $sent;

    public function __construct(ContainerInterface $container)
    {
        $this->sent = new BufferingLogger();
        $manager = $container->get('doctrine.orm.default_entity_manager');
        $organization = $container->get(RowSecurityOrganization::class);
        \assert($manager instanceof EntityManager && $organization instanceof RowSecurityOrganization);

        $this->connection = DriverManager::getConnection(
            $manager->getConnection()->getParams(),
            (clone $manager->getConnection()->getConfiguration())->setMiddlewares([
                new RowSecurityMiddleware($organization),
                new Middleware($this->sent),
            ]),
        );
        $this->manager = new EntityManager($this->connection, $manager->getConfiguration());
    }

    /** Rolls back whatever is open. The log is emptied last, because the logger prints what it still holds. */
    public function close(): void
    {
        if ($this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }

        $this->connection->close();
        $this->sent->cleanLogs();
    }

    /**
     * @param callable(): mixed $read
     *
     * @return array{string, list<mixed>} the ordered statement the read sent, with its parameters
     */
    public function orderedStatementOf(callable $read): array
    {
        return $this->statementOf($read, 'ORDER BY');
    }

    /**
     * @param callable(): mixed $read
     *
     * @return array{string, list<mixed>}
     */
    private function statementOf(callable $read, string $holding): array
    {
        $this->sent->cleanLogs();
        $read();

        /** @var list<array{string, string, array{sql?: string, params?: array<int, mixed>}}> $statements */
        $statements = $this->sent->cleanLogs();

        foreach ($statements as [, , $context]) {
            $sql = $context['sql'] ?? '';

            if (\str_contains($sql, $holding)) {
                return [$sql, \array_values($context['params'] ?? [])];
            }
        }

        throw new RuntimeException(\sprintf('The read sent no statement holding "%s".', $holding));
    }

    /**
     * The plan of the first query over a table that the read sent.
     *
     * @param callable(): mixed $read
     */
    public function planOf(callable $read): string
    {
        [$sql, $params] = $this->statementOf($read, ' FROM ');
        $plan = $this->connection->fetchOne('EXPLAIN (FORMAT JSON) ' . $sql, $params);
        \assert(\is_string($plan));

        return $plan;
    }
}
