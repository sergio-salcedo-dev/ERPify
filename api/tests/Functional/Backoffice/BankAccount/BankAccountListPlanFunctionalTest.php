<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Backoffice\BankAccount;

use Doctrine\DBAL\Connection;
use Erpify\Backoffice\BankAccount\Infrastructure\Persistence\Doctrine\DoctrineBankAccountCollectionSearchRepository;
use Erpify\Backoffice\BankAccount\Infrastructure\Persistence\Doctrine\DoctrineBankAccountCounter;
use Erpify\Backoffice\BankAccount\Infrastructure\Persistence\Doctrine\DoctrineBankAccountEvidenceRepository;
use Erpify\Backoffice\BankAccount\Infrastructure\Persistence\Doctrine\DoctrineBankAccountIbanLookupRepository;
use Erpify\Backoffice\BankAccount\Infrastructure\Persistence\Doctrine\DoctrineBankAccountRepository;
use Erpify\Backoffice\BankAccount\Infrastructure\Persistence\Doctrine\DoctrineBankAccountSearchRepository;
use Erpify\Shared\Search\Domain\Filter;
use Erpify\Shared\Search\Domain\Filters;
use Erpify\Shared\Search\Domain\SearchCriteria;
use Erpify\Shared\Search\Infrastructure\Persistence\Doctrine\DoctrineSearchEngine;
use Erpify\Shared\Search\Infrastructure\Persistence\Doctrine\NormalizedTextFieldNormalizer;
use Erpify\Shared\Tenancy\Infrastructure\Dbal\RowSecuritySetting;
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
 * How accounts and their evidence are read, over two organizations of as many accounts each with their rows
 * interleaved, and as the application's role, so a plan carries the comparison of the policy.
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
        OwnerConnection::compact($connection, 'bank', 'bank_account', 'bank_account_evidence');
        $connection->beginTransaction();

        $this->organizationId = Uuid::generate();
        $this->seed($connection, $this->organizationId, Uuid::generate());
        $this->service(ScopedTenantContext::class)->enter($this->organizationId);

        foreach (['bank', 'bank_account', 'bank_account_evidence'] as $table) {
            OwnerConnection::letAnalyze($connection, $table);
        }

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
    #[DataProvider('provideAPageOfOneBankIsReadInOrderFromTheSameIndexesCases')]
    public function aPageOfOneBankIsReadInOrderFromTheSameIndexes(?string $sort, string $index): void
    {
        $repository = new DoctrineBankAccountSearchRepository(
            $this->logged->manager,
            $this->service(DoctrineSearchEngine::class),
        );
        $plan = $this->logged->planOf(fn (): mixed => $repository->search(
            $this->organizationId,
            $this->bankId,
            new SearchCriteria(limit: 25, sort: $sort),
        ));

        $this->assertReadsBy($index, 'organization_id', $plan);
        $this->assertStringNotContainsString('"Node Type": "Sort"', $plan);
    }

    /**
     * Read in order until the page is full, passing over the other banks' accounts, because a bank here holds one
     * account in ten.
     *
     * @return iterable<string, array{string|null, string}>
     */
    public static function provideAPageOfOneBankIsReadInOrderFromTheSameIndexesCases(): iterable
    {
        yield 'no order asked for' => [null, 'uniq_bank_account_organization_id'];
        yield 'holder' => ['holderName', 'idx_bank_account_organization_holder_name_id'];
        yield 'creation' => ['createdAt', 'idx_bank_account_organization_created_at_id'];
        yield 'last change' => ['updatedAt', 'idx_bank_account_organization_updated_at_id'];
    }

    #[Test]
    public function theAccountsOfABankAreCountedByTheIndexOfItsBank(): void
    {
        $counter = new DoctrineBankAccountCounter($this->logged->manager);
        $repository = new DoctrineBankAccountRepository($this->logged->manager);

        foreach (
            [
                fn (): mixed => $counter->countsByBankIds($this->organizationId, [$this->bankId]),
                fn (): mixed => $repository->countByBankId($this->organizationId, $this->bankId),
            ] as $count
        ) {
            $this->assertReadsBy('idx_bank_account_organization_bank', 'bank_id', $this->logged->planOf($count));
        }

        $this->assertSame(
            [$this->bankId => self::ACCOUNTS_PER_BANK],
            $counter->countsByBankIds($this->organizationId, [$this->bankId]),
        );
    }

    #[Test]
    public function anIbanIsLookedUpByItsUniqueIndex(): void
    {
        $lookup = new DoctrineBankAccountIbanLookupRepository($this->logged->manager);

        $this->assertReadsBy(
            'uniq_bank_account_organization_iban',
            'iban',
            $this->logged->planOf(fn (): mixed => $lookup->findByIban($this->organizationId, 'XNOBODY')),
        );
    }

    #[Test]
    public function theEvidenceOfAnAccountIsReadByTheIndexOfItsAccount(): void
    {
        $evidence = new DoctrineBankAccountEvidenceRepository($this->logged->manager);
        $accountId = $this->logged->connection->fetchOne('SELECT bank_account_id FROM bank_account_evidence LIMIT 1');
        $this->assertIsString($accountId);

        $this->assertReadsBy(
            'idx_bank_account_evidence_organization_account',
            'bank_account_id',
            $this->logged->planOf(fn (): mixed => $evidence->findByBankAccountId($this->organizationId, $accountId)),
        );
    }

    /**
     * The same statement over the same rows with the trigram index there, once as the owner, whom no policy holds, and
     * once as the application's role. The index is built and dropped by a transaction that is rolled back.
     */
    #[Test]
    public function behindThePolicyASearchByPartOfTheHoldersNameIgnoresATrigramIndex(): void
    {
        [$sql, $params] = $this->logged->orderedStatementOf(fn (): mixed => $this->collection(new SearchCriteria(
            limit: 25,
            filters: new Filters(Filter::contains('holderName', 'matches nobody')),
        )));
        $role = $this->logged->connection->fetchOne('SELECT quote_ident(current_user)');
        $this->assertIsString($role);
        $this->logged->connection->rollBack();

        $owner = OwnerConnection::openBeside($this->logged->connection);
        $owner->beginTransaction();

        try {
            $this->seed($owner, $this->organizationId, Uuid::generate());
            $owner->executeStatement(
                'CREATE INDEX probe_holder_trgm ON bank_account USING gin (holder_name_normalized gin_trgm_ops)',
            );
            $owner->executeStatement('ANALYZE bank, bank_account');
            $asOwner = $this->explain($owner, $sql, $params);

            $owner->executeStatement('SET LOCAL ROLE ' . $role);
            $owner->executeQuery('SELECT set_config(?, ?, true)', [RowSecuritySetting::NAME, $this->organizationId]);
            $asApplication = $this->explain($owner, $sql, $params);
        } finally {
            $owner->rollBack();
            $owner->close();
        }

        $this->assertStringContainsString('probe_holder_trgm', $asOwner, 'the premise: it would serve the search');
        $this->assertStringContainsString('InitPlan', $asApplication, 'the premise: the policy holds it');
        $this->assertStringContainsString('matches nobody', $asApplication);
        $this->assertStringNotContainsString('probe_holder_trgm', $asApplication);
    }

    /**
     * @param list<mixed> $params
     */
    private function explain(Connection $connection, string $sql, array $params): string
    {
        $plan = $connection->fetchOne('EXPLAIN (FORMAT JSON) ' . $sql, $params);
        $this->assertIsString($plan);

        return $plan;
    }

    private function assertReadsBy(string $index, string $column, string $plan): void
    {
        $this->assertMatchesRegularExpression(
            \sprintf('/"Index Name": "%s"[^{}]*"Index Cond": "[^"]*\b%s\b/', $index, $column),
            $plan,
        );
        $this->assertStringContainsString('"Subplan Name": "InitPlan', $plan, 'the policy asks the setting once');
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
            $this->seedEvidence($connection);
        }
    }

    /** Two documents for every fifth account of the organization in context, the only ones the policy lets it read. */
    private function seedEvidence(Connection $connection): void
    {
        $connection->executeStatement(
            'WITH held AS (SELECT gen_random_uuid() AS document, id AS account, organization_id '
            . 'FROM (SELECT id, organization_id, ROW_NUMBER() OVER () AS n FROM bank_account) numbered, '
            . 'generate_series(1, 2) WHERE n % 5 = 0), '
            . 'series AS (INSERT INTO document_series (id, organization_id, created_at) '
            . 'SELECT document, organization_id, now() FROM held), '
            . 'documents AS (INSERT INTO document (id, organization_id, scope_id, series_id, uploader_id, state, '
            . 'digest, size_bytes, retention_reason, legal_basis, next_scan_at, created_at, updated_at) '
            . "SELECT document, organization_id, document, document, document, 'ready', repeat('b', 64), 5, "
            . "'contract-execution', 'legitimate-interests', now(), now(), now() FROM held) "
            . 'INSERT INTO bank_account_evidence '
            . '(id, organization_id, bank_account_id, document_id, kind, attached_at) '
            . "SELECT gen_random_uuid(), organization_id, account, document, 'ownership-certificate', now() FROM held",
        );
    }
}
