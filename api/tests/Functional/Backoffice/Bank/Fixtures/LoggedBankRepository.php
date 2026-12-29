<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Backoffice\Bank\Fixtures;

use Doctrine\DBAL\Connection;
use Erpify\Backoffice\Bank\Infrastructure\Persistence\Doctrine\DoctrineBankRepository;
use Erpify\Shared\Search\Domain\SearchCriteria;
use Erpify\Shared\Search\Infrastructure\Persistence\Doctrine\AsciiUpperTextFieldNormalizer;
use Erpify\Shared\Search\Infrastructure\Persistence\Doctrine\DoctrineSearchEngine;
use Erpify\Shared\Search\Infrastructure\Persistence\Doctrine\NormalizedTextFieldNormalizer;
use Erpify\Tests\Functional\LoggedEntityManager;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * The bank repository over a {@see LoggedEntityManager}.
 */
final readonly class LoggedBankRepository
{
    public Connection $connection;

    private LoggedEntityManager $logged;

    private DoctrineBankRepository $repository;

    public function __construct(ContainerInterface $container)
    {
        $engine = $container->get(DoctrineSearchEngine::class);
        \assert($engine instanceof DoctrineSearchEngine);
        $this->logged = new LoggedEntityManager($container);
        $this->connection = $this->logged->connection;
        $this->repository = new DoctrineBankRepository(
            $this->logged->manager,
            $engine,
            new NormalizedTextFieldNormalizer(),
            new AsciiUpperTextFieldNormalizer(),
        );
    }

    public function close(): void
    {
        $this->logged->close();
    }

    /**
     * @return array{int, string, list<mixed>} how many banks the page holds, and the ordered statement that read it
     *                                         with its parameters
     */
    public function search(string $organizationId, SearchCriteria $criteria): array
    {
        $held = 0;
        $statement = $this->logged->orderedStatementOf(
            function () use ($organizationId, $criteria, &$held): void {
                $held = \count($this->repository->search($organizationId, $criteria)->items);
            },
        );

        return [$held, ...$statement];
    }
}
