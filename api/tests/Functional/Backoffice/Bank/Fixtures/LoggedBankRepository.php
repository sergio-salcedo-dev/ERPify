<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Backoffice\Bank\Fixtures;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Logging\Middleware;
use Doctrine\ORM\EntityManager;
use Erpify\Backoffice\Bank\Infrastructure\Persistence\Doctrine\DoctrineBankRepository;
use Erpify\Shared\Search\Domain\SearchCriteria;
use Erpify\Shared\Search\Infrastructure\Persistence\Doctrine\AsciiUpperTextFieldNormalizer;
use Erpify\Shared\Search\Infrastructure\Persistence\Doctrine\DoctrineSearchEngine;
use Erpify\Shared\Search\Infrastructure\Persistence\Doctrine\NormalizedTextFieldNormalizer;
use Erpify\Shared\Tenancy\Infrastructure\Dbal\RowSecurityMiddleware;
use Erpify\Shared\Tenancy\Infrastructure\Dbal\RowSecurityOrganization;
use RuntimeException;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\ErrorHandler\BufferingLogger;

/**
 * The bank repository over a connection of its own that logs each statement, so a test can explain the very statement
 * a search sent rather than a copy of it.
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 */
final readonly class LoggedBankRepository
{
    public Connection $connection;

    private BufferingLogger $sent;

    private DoctrineBankRepository $repository;

    public function __construct(ContainerInterface $container)
    {
        $this->sent = new BufferingLogger();
        $manager = $container->get('doctrine.orm.default_entity_manager');
        $engine = $container->get(DoctrineSearchEngine::class);
        $organization = $container->get(RowSecurityOrganization::class);
        \assert($manager instanceof EntityManager && $engine instanceof DoctrineSearchEngine);
        \assert($organization instanceof RowSecurityOrganization);

        $this->connection = DriverManager::getConnection(
            $manager->getConnection()->getParams(),
            (clone $manager->getConnection()->getConfiguration())->setMiddlewares([
                new RowSecurityMiddleware($organization),
                new Middleware($this->sent),
            ]),
        );
        $this->repository = new DoctrineBankRepository(
            new EntityManager($this->connection, $manager->getConfiguration()),
            $engine,
            new NormalizedTextFieldNormalizer(),
            new AsciiUpperTextFieldNormalizer(),
        );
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
     * @return array{int, string, list<mixed>} how many banks the page holds, and the ordered statement that read it
     *                                         with its parameters
     */
    public function search(string $organizationId, SearchCriteria $criteria): array
    {
        $this->sent->cleanLogs();
        $page = $this->repository->search($organizationId, $criteria);

        /** @var list<array{string, string, array{sql?: string, params?: array<int, mixed>}}> $statements */
        $statements = $this->sent->cleanLogs();

        foreach ($statements as [, , $context]) {
            $sql = $context['sql'] ?? '';

            if (\str_contains($sql, 'ORDER BY')) {
                return [\count($page->items), $sql, \array_values($context['params'] ?? [])];
            }
        }

        throw new RuntimeException('The repository sent no ordered query.');
    }
}
