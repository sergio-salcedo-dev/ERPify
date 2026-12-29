<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Backoffice\BankAccount;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\ForeignKeyConstraintViolationException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\EntityManagerInterface;
use Erpify\Backoffice\Bank\Domain\Entity\Bank;
use Erpify\Backoffice\BankAccount\Domain\BankAccountDetails;
use Erpify\Backoffice\BankAccount\Domain\Entity\BankAccount;
use Erpify\Backoffice\BankAccount\Domain\Entity\BankAccountEvidence;
use Erpify\Backoffice\BankAccount\Domain\Enum\EvidenceKind;
use Erpify\Backoffice\BankAccount\Domain\Exception\EvidenceAlreadyAttached;
use Erpify\Backoffice\BankAccount\Infrastructure\Persistence\Doctrine\DoctrineBankAccountCollectionSearchRepository;
use Erpify\Backoffice\BankAccount\Infrastructure\Persistence\Doctrine\DoctrineBankAccountCounter;
use Erpify\Backoffice\BankAccount\Infrastructure\Persistence\Doctrine\DoctrineBankAccountEvidenceRepository;
use Erpify\Backoffice\BankAccount\Infrastructure\Persistence\Doctrine\DoctrineBankAccountIbanLookupRepository;
use Erpify\Backoffice\BankAccount\Infrastructure\Persistence\Doctrine\DoctrineBankAccountRepository;
use Erpify\Backoffice\BankAccount\Infrastructure\Persistence\Doctrine\DoctrineBankAccountSearchRepository;
use Erpify\Organization\Organization\Domain\Entity\Organization;
use Erpify\Shared\Persistence\Domain\Exception\ConcurrentUniqueWrite;
use Erpify\Shared\Search\Domain\SearchCriteria;
use Erpify\Shared\Search\Infrastructure\Persistence\Doctrine\DoctrineSearchEngine;
use Erpify\Shared\Search\Infrastructure\Persistence\Doctrine\NormalizedTextFieldNormalizer;
use Erpify\Shared\Tenancy\Infrastructure\ScopedTenantContext;
use Erpify\Shared\Uuid\Domain\Uuid;
use Erpify\Tests\Functional\ResolvesContainerServices;
use Erpify\Tests\Support\Database\OwnerConnection;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Every account query over two organizations that hold one account each, with the same holder and the same IBAN:
 * whatever is asked for one of them is answered from its own rows, and the database refuses a row across both.
 *
 * It runs as the owner of the database, whom no policy holds, so what it proves is each query's own predicate: as the
 * application's role one that lost it would be answered by the policy and pass.
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 *
 * @internal
 */
#[CoversClass(DoctrineBankAccountRepository::class)]
#[CoversClass(DoctrineBankAccountCounter::class)]
#[CoversClass(DoctrineBankAccountSearchRepository::class)]
#[CoversClass(DoctrineBankAccountCollectionSearchRepository::class)]
#[CoversClass(DoctrineBankAccountIbanLookupRepository::class)]
#[CoversClass(DoctrineBankAccountEvidenceRepository::class)]
final class BankAccountIsolationFunctionalTest extends KernelTestCase
{
    use ResolvesContainerServices;

    private const string IBAN = 'ES9121000418450200051332';

    private EntityManagerInterface $entityManager;

    private Connection $connection;

    private DoctrineBankAccountRepository $accounts;

    private BankAccount $mine;

    private BankAccount $theirs;

    #[Override]
    protected function setUp(): void
    {
        self::bootKernel();
        $this->entityManager = OwnerConnection::entityManagerBeside($this->service(EntityManagerInterface::class));
        $this->connection = $this->entityManager->getConnection();
        $this->connection->beginTransaction();
        $this->accounts = new DoctrineBankAccountRepository($this->entityManager);
        $this->mine = $this->accountOf('Mine');
        $this->theirs = $this->accountOf('Theirs');
        $this->service(ScopedTenantContext::class)->enter($this->mine->getOrganizationId());
    }

    protected function tearDown(): void
    {
        $this->connection->rollBack();
        parent::tearDown();
    }

    #[Test]
    public function anAccountIsFoundByItsOwnOrganizationAndByNoOther(): void
    {
        $id = self::idOf($this->mine);
        $theirs = $this->theirs->getOrganizationId();

        $this->assertSame($this->mine, $this->accounts->findById($this->mine->getOrganizationId(), $id));
        $this->assertSame($this->mine, $this->accounts->findByIdForUpdate($this->mine->getOrganizationId(), $id));
        $this->assertNull($this->accounts->findById($theirs, $id));
        $this->assertNull($this->accounts->findByIdForUpdate($theirs, $id));
    }

    #[Test]
    public function theAccountsOfABankAreCountedForItsOwnOrganizationAlone(): void
    {
        $counter = new DoctrineBankAccountCounter($this->entityManager);
        $bankId = $this->mine->getBankId();

        $this->assertSame(1, $this->accounts->countByBankId($this->mine->getOrganizationId(), $bankId));
        $this->assertSame(0, $this->accounts->countByBankId($this->theirs->getOrganizationId(), $bankId));
        $this->assertSame([$bankId => 1], $counter->countsByBankIds($this->mine->getOrganizationId(), [$bankId]));
        $this->assertSame([], $counter->countsByBankIds($this->theirs->getOrganizationId(), [$bankId]));
    }

    #[Test]
    public function aListHoldsTheAccountsOfItsOrganizationAlone(): void
    {
        $organizationId = $this->mine->getOrganizationId();
        $engine = $this->service(DoctrineSearchEngine::class);
        $ofABank = new DoctrineBankAccountSearchRepository($this->entityManager, $engine);
        $all = new DoctrineBankAccountCollectionSearchRepository(
            $this->entityManager,
            $engine,
            new NormalizedTextFieldNormalizer(),
        );

        $page = $ofABank->search($organizationId, $this->mine->getBankId(), new SearchCriteria());
        $this->assertSame([$this->mine], [...$page->items]);
        $page = $ofABank->search($organizationId, $this->theirs->getBankId(), new SearchCriteria());
        $this->assertSame([], [...$page->items]);

        $rows = [...$all->search($organizationId, new SearchCriteria())->items];
        $this->assertCount(1, $rows);
        $this->assertSame(self::idOf($this->mine), $rows[0]->id);
    }

    #[Test]
    public function anIbanTwoOrganizationsHoldIsLookedUpInOne(): void
    {
        $lookup = new DoctrineBankAccountIbanLookupRepository($this->entityManager);

        $this->assertSame(
            self::idOf($this->mine),
            $lookup->findByIban($this->mine->getOrganizationId(), self::IBAN)?->id,
        );
        $this->assertSame(
            self::idOf($this->theirs),
            $lookup->findByIban($this->theirs->getOrganizationId(), self::IBAN)?->id,
        );
    }

    #[Test]
    public function anIbanAnOrganizationAlreadyHoldsIsAConflict(): void
    {
        $this->expectException(ConcurrentUniqueWrite::class);

        $this->accounts->save(BankAccount::create(
            Uuid::generate(),
            $this->mine->getOrganizationId(),
            $this->mine->getBankId(),
            new BankAccountDetails('Somebody else', self::IBAN),
        ));
    }

    #[Test]
    public function anAccountInABankOfAnotherOrganizationIsRefusedByTheDatabase(): void
    {
        $this->expectException(ForeignKeyConstraintViolationException::class);
        $this->expectExceptionMessageIsOrContains('fk_bank_account_organization_bank');

        $this->accounts->save(BankAccount::create(
            Uuid::generate(),
            $this->mine->getOrganizationId(),
            $this->theirs->getBankId(),
            new BankAccountDetails('Across', 'DE89370400440532013000'),
        ));
    }

    #[Test]
    public function evidenceIsReadByItsOwnOrganizationAlone(): void
    {
        $evidence = new DoctrineBankAccountEvidenceRepository($this->entityManager);
        $link = $this->evidenceOf($this->mine, $this->mine->getOrganizationId());
        $evidence->save($link);

        $mine = $this->mine->getOrganizationId();
        $theirs = $this->theirs->getOrganizationId();
        $this->assertSame([$link], $evidence->findByBankAccountId($mine, $link->bankAccountId()));
        $this->assertSame([], $evidence->findByBankAccountId($theirs, $link->bankAccountId()));
        $this->assertSame($link, $evidence->findByDocumentId($mine, $link->documentId()));
        $this->assertNull($evidence->findByDocumentId($theirs, $link->documentId()));
    }

    #[Test]
    public function evidenceOfAnotherOrganizationsAccountIsRefusedByTheDatabase(): void
    {
        $evidence = new DoctrineBankAccountEvidenceRepository($this->entityManager);

        $this->expectException(ForeignKeyConstraintViolationException::class);
        $this->expectExceptionMessageIsOrContains('fk_bank_account_evidence_organization_account');

        $evidence->save($this->evidenceOf($this->theirs, $this->mine->getOrganizationId()));
    }

    #[Test]
    public function anotherOrganizationsDocumentAsEvidenceIsRefusedByTheDatabase(): void
    {
        $evidence = new DoctrineBankAccountEvidenceRepository($this->entityManager);
        $document = $this->documentOf($this->theirs->getOrganizationId());

        $this->expectException(ForeignKeyConstraintViolationException::class);
        $this->expectExceptionMessageIsOrContains('fk_bank_account_evidence_organization_document');

        $evidence->save($this->evidenceOf($this->mine, $this->mine->getOrganizationId(), $document));
    }

    #[Test]
    public function onlyTheDocumentHeldTwiceIsEvidenceAlreadyAttached(): void
    {
        $evidence = new DoctrineBankAccountEvidenceRepository($this->entityManager);
        $link = $this->evidenceOf($this->mine, $this->mine->getOrganizationId());
        $evidence->save($link);

        $this->connection->createSavepoint('before');

        try {
            $evidence->save($this->evidenceOf($this->mine, $this->mine->getOrganizationId(), $link->documentId()));
            $this->fail('A document became evidence twice.');
        } catch (EvidenceAlreadyAttached) {
            $this->connection->rollbackSavepoint('before');
        }

        $this->entityManager = $this->managerOverTheOpenTransaction();
        $evidence = new DoctrineBankAccountEvidenceRepository($this->entityManager);

        $this->expectException(UniqueConstraintViolationException::class);

        $evidence->save($this->evidenceOf($this->mine, $this->mine->getOrganizationId(), null, $link->id()));
    }

    /** A refused flush closes the manager it ran on; the transaction it ran in goes on. */
    private function managerOverTheOpenTransaction(): EntityManagerInterface
    {
        return new EntityManager($this->connection, $this->entityManager->getConfiguration());
    }

    private function evidenceOf(
        BankAccount $account,
        string $organizationId,
        ?string $documentId = null,
        ?string $id = null,
    ): BankAccountEvidence {
        return BankAccountEvidence::attach(
            $id ?? Uuid::generate(),
            $organizationId,
            self::idOf($account),
            $documentId ?? $this->documentOf($organizationId),
            EvidenceKind::OwnershipCertificate,
        );
    }

    private function documentOf(string $organizationId): string
    {
        $id = Uuid::generate();
        $this->connection->executeStatement(
            'INSERT INTO document_series (id, organization_id, created_at) VALUES (:id, :organization, NOW())',
            ['id' => $id, 'organization' => $organizationId],
        );
        $this->connection->executeStatement(
            'INSERT INTO document (id, organization_id, scope_id, series_id, uploader_id, state, digest, size_bytes, '
            . 'retention_reason, legal_basis, next_scan_at, created_at, updated_at) '
            . "VALUES (:id, :organization, :id, :id, :id, 'ready', repeat('b', 64), 5, 'contract-execution', "
            . "'legitimate-interests', NOW(), NOW(), NOW())",
            ['id' => $id, 'organization' => $organizationId],
        );

        return $id;
    }

    private static function idOf(BankAccount $account): string
    {
        $id = $account->getId();
        self::assertNotNull($id);

        return $id;
    }

    private function accountOf(string $organizationName): BankAccount
    {
        $organizationId = Uuid::generate();
        $bankId = Uuid::generate();
        $this->entityManager->persist(Organization::provision($organizationId, $organizationName));
        $this->entityManager->flush();
        $this->entityManager->persist(Bank::create($bankId, $organizationId, 'Shared Name', 'SHARED'));
        $this->entityManager->flush();

        $account = BankAccount::create(
            Uuid::generate(),
            $organizationId,
            $bankId,
            new BankAccountDetails('Shared Holder', self::IBAN),
        );
        $this->accounts->save($account);

        return $account;
    }
}
