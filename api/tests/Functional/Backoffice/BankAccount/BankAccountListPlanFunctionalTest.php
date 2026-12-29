<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Backoffice\BankAccount;

use Doctrine\DBAL\Connection;
use Erpify\Backoffice\BankAccount\Infrastructure\Persistence\Doctrine\DoctrineBankAccountCollectionSearchRepository;
use Erpify\Backoffice\BankAccount\Infrastructure\Persistence\Doctrine\DoctrineBankAccountCounter;
use Erpify\Backoffice\BankAccount\Infrastructure\Persistence\Doctrine\DoctrineBankAccountSearchRepository;
use Erpify\Shared\Search\Domain\Filter;
use Erpify\Shared\Search\Domain\Filters;
use Erpify\Shared\Search\Domain\SearchCriteria;
use Erpify\Shared\Search\Infrastructure\Persistence\Doctrine\DoctrineSearchEngine;
use Erpify\Shared\Search\Infrastructure\Persistence\Doctrine\NormalizedTextFieldNormalizer;
use Erpify\Shared\Tenancy\Infrastructure\ScopedTenantContext;
use Erpify\Shared\Uuid\Domain\Uuid;
use Erpify\Tests\Functional\LoggedEntityManager;
use Erpify\Tests\Functional\ResolvesContainerServices;
use Erpify\Tests\Support\Database\OwnerConnection;
use Override;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * How the account lists are read, over two organizations of as many accounts each with their rows interleaved, and as
 * the application's role, so a plan carries the comparison of the policy.
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 *
 * @internal
 */
#[CoversNothing]
final class BankAccountListPlanFunctionalTest extends KernelTestCase
{
    use ResolvesContainerServices;

    private const int BANKS_EACH = 10;

    private const int ACCOUNTS_PER_BANK = 1000;

    private LoggedEntityManager $logged;

    private string $organizationId;

    private string $bankId;

    #[Override]
    protected function setUp(): void
    {
        self::bootKernel();
        $this->logged = new LoggedEntityManager(self::getContainer());
        $connection = $this->logged->connection;
        OwnerConnection::compact($connection, 'bank', 'bank_account');
        $connection->beginTransaction();

        $this->organizationId = Uuid::generate();
        $this->seed($connection, $this->organizationId, Uuid::generate());
        $this->service(ScopedTenantContext::class)->enter($this->organizationId);

        $bankId = $connection->fetchOne('SELECT id FROM bank ORDER BY id LIMIT 1');
        $this->assertIsString($bankId);
        $this->bankId = $bankId;
        $this->assertSame(
            self::BANKS_EACH * self::ACCOUNTS_PER_BANK,
            $connection->fetchOne('SELECT count(*) FROM bank_account'),
            'a policy holds it',
        );
    }

    protected function tearDown(): void
    {
        $this->logged->close();
        parent::tearDown();
    }

    #[Test]
    #[DataProvider('provideAPageIsReadInOrderFromTheIndexOfItsOrganizationCases')]
    public function aPageIsReadInOrderFromTheIndexOfItsOrganization(string $sort, string $index): void
    {
        $plan = $this->logged->planOf(fn (): mixed => $this->collection(new SearchCriteria(limit: 25, sort: $sort)));

        $this->assertStringContainsString(\sprintf('"Index Name": "%s"', $index), $plan);
        $this->assertReadsItsOrganizationAlone($plan);
        $this->assertStringNotContainsString('"Node Type": "Sort"', $plan);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function provideAPageIsReadInOrderFromTheIndexOfItsOrganizationCases(): iterable
    {
        yield 'holder' => ['holderName', 'idx_bank_account_organization_holder_name_id'];
        yield 'creation' => ['createdAt', 'idx_bank_account_organization_created_at_id'];
        yield 'last change' => ['updatedAt', 'idx_bank_account_organization_updated_at_id'];
    }

    #[Test]
    public function aSearchByAPartOfTheHoldersNameReadsTheAccountsOfItsOrganizationAlone(): void
    {
        $plan = $this->logged->planOf(fn (): mixed => $this->collection(new SearchCriteria(
            limit: 25,
            filters: new Filters(Filter::contains('holderName', 'matches nobody')),
        )));

        $this->assertReadsItsOrganizationAlone($plan);
        $this->assertStringContainsString('matches nobody', $plan, 'the premise: the filter is in the plan');
        $this->assertDoesNotMatchRegularExpression(
            '/"Index Cond": "[^"]*(?:~~|holder_name_normalized)/',
            $plan,
            'behind a policy the server searches no index with LIKE',
        );
    }

    #[Test]
    public function theAccountsOfOneBankAreFoundByItsIndex(): void
    {
        $repository = new DoctrineBankAccountSearchRepository(
            $this->logged->manager,
            $this->service(DoctrineSearchEngine::class),
        );
        $plan = $this->logged->planOf(fn (): mixed => $repository->search(
            $this->organizationId,
            $this->bankId,
            new SearchCriteria(limit: 25),
        ));

        $this->assertReadsItsOrganizationAlone($plan);
    }

    #[Test]
    public function theCountOfABankIsOfItsOrganization(): void
    {
        $counter = new DoctrineBankAccountCounter($this->logged->manager);

        $this->assertSame(
            [$this->bankId => self::ACCOUNTS_PER_BANK],
            $counter->countsByBankIds($this->organizationId, [$this->bankId]),
        );
    }

    private function assertReadsItsOrganizationAlone(string $plan): void
    {
        $this->assertDoesNotMatchRegularExpression(
            '/"Node Type": "Seq Scan"[^{}]*"Relation Name": "bank_account"/',
            $plan,
        );
        $this->assertMatchesRegularExpression('/"Index Name": "\w*bank_account_organization_\w+"/', $plan);
        $this->assertMatchesRegularExpression('/"Index Cond": "\(+organization_id = /', $plan);
        $this->assertStringContainsString('"Subplan Name": "InitPlan', $plan, 'the policy asks the setting once');
    }

    private function collection(SearchCriteria $criteria): mixed
    {
        return (new DoctrineBankAccountCollectionSearchRepository(
            $this->logged->manager,
            $this->service(DoctrineSearchEngine::class),
            new NormalizedTextFieldNormalizer(),
        ))->search($this->organizationId, $criteria);
    }

    private function seed(Connection $connection, string ...$organizationIds): void
    {
        foreach (\array_values($organizationIds) as $offset => $organizationId) {
            $values = ['organization' => $organizationId, 'offset' => $offset];
            $connection->executeStatement(
                "INSERT INTO organization (id, name, created_at, updated_at) VALUES (?, 'Plan', now(), now())",
                [$organizationId],
            );
            $this->service(ScopedTenantContext::class)->enter($organizationId);
            $connection->executeStatement(
                'INSERT INTO bank (id, organization_id, name, name_normalized, short_name, created_at, updated_at) '
                . "SELECT gen_random_uuid(), CAST(:organization AS UUID), 'Bank ' || g, 'bank ' || g, 'BK' || g, "
                . "now(), now() + CAST(:offset AS INT) * interval '1 second' FROM generate_series(1, "
                . self::BANKS_EACH . ') g',
                $values,
            );
            $connection->executeStatement(
                'INSERT INTO bank_account (id, organization_id, bank_id, holder_name, holder_name_normalized, iban, '
                . 'currency, status, created_at, updated_at) '
                . "SELECT gen_random_uuid(), b.organization_id, b.id, 'Holder ' || md5(b.name || g), "
                . "'holder ' || md5(b.name || g), 'X' || upper(md5(b.name || g)), 'EUR', 'ACTIVE', "
                . "now() - (20 * g + 2 * CAST(right(b.name, 1) AS INT) + :offset) * interval '1 minute', "
                . "now() - (20 * g + 2 * CAST(right(b.name, 1) AS INT) + :offset) * interval '1 second' "
                . 'FROM bank b, generate_series(1, ' . self::ACCOUNTS_PER_BANK . ') g '
                . 'WHERE b.organization_id = CAST(:organization AS UUID)',
                $values,
            );
        }

        OwnerConnection::letAnalyze($connection, 'bank');
        OwnerConnection::letAnalyze($connection, 'bank_account');
    }
}
