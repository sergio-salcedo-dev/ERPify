<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Backoffice\Bank;

use Doctrine\DBAL\Connection;
use Erpify\Shared\Search\Domain\SearchCriteria;
use Erpify\Shared\Uuid\Domain\Uuid;
use Erpify\Tests\Functional\Backoffice\Bank\Fixtures\LoggedBankRepository;
use Erpify\Tests\Functional\SeatsAnOrganization;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Every order of the bank list is read from the index led by the organization, already sorted, over a population the
 * test seeds: two organizations whose rows are interleaved, so an index that does not start at the organization has to
 * step over the other's. The unique indexes carry no id, so the tie-break is sorted incrementally, a row at a time;
 * what may not appear is a sort of the whole organization. The statement is the one the repository sent.
 *
 * @internal
 */
#[CoversNothing]
final class BankListPlanFunctionalTest extends KernelTestCase
{
    use SeatsAnOrganization;

    private const int BANKS_EACH = 10000;

    #[DataProvider('provideAPageIsReadInOrderFromTheIndexOfItsOrganizationCases')]
    public function testAPageIsReadInOrderFromTheIndexOfItsOrganization(string $sort, string $index): void
    {
        self::bootKernel();
        $this->enterOrganization();
        $repository = new LoggedBankRepository(self::getContainer());
        $connection = $repository->connection;
        $connection->beginTransaction();

        try {
            $mine = Uuid::generate();
            $this->seed($connection, $mine, Uuid::generate());

            $plan = $this->planOfThePage($repository, $mine, $sort);
        } finally {
            $repository->close();
        }

        $this->assertStringContainsString(\sprintf('"Index Name": "%s"', $index), $plan);
        $this->assertStringContainsString('"Index Cond": "(organization_id = ', $plan);
        $this->assertDoesNotMatchRegularExpression('/"Node Type": "(?:Seq Scan|Sort)"/', $plan);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function provideAPageIsReadInOrderFromTheIndexOfItsOrganizationCases(): iterable
    {
        yield 'name' => ['name', 'uniq_bank_organization_name_normalized'];
        yield 'short name' => ['shortName', 'uniq_bank_organization_short_name'];
        yield 'creation' => ['createdAt', 'idx_bank_organization_created_at_id'];
        yield 'last change' => ['updatedAt', 'idx_bank_organization_updated_at_id'];
    }

    private function seed(Connection $connection, string ...$organizationIds): void
    {
        foreach (\array_values($organizationIds) as $offset => $organizationId) {
            $connection->executeStatement(
                "INSERT INTO organization (id, name, created_at, updated_at) VALUES (?, 'Plan', now(), now())",
                [$organizationId],
            );
            $connection->executeStatement(
                'INSERT INTO bank (id, organization_id, name, name_normalized, short_name, created_at, updated_at) '
                . "SELECT gen_random_uuid(), CAST(:organization AS UUID), 'Bank ' || md5(g::text), "
                . "'bank ' || md5(g::text), upper(left(md5(g::text), 12)), "
                . "now() - (2 * g + :offset) * interval '1 minute', now() - (2 * g + :offset) * interval '1 second' "
                . 'FROM generate_series(1, ' . self::BANKS_EACH . ') g',
                ['organization' => $organizationId, 'offset' => $offset],
            );
        }

        $connection->executeStatement('ANALYZE bank');
    }

    private function planOfThePage(LoggedBankRepository $repository, string $organizationId, string $sort): string
    {
        [$held, $sql, $params] = $repository->search($organizationId, new SearchCriteria(limit: 25, sort: $sort));
        $this->assertSame(25, $held);

        $plan = $repository->connection->fetchOne('EXPLAIN (FORMAT JSON) ' . $sql, $params);
        $this->assertIsString($plan);

        return $plan;
    }
}
