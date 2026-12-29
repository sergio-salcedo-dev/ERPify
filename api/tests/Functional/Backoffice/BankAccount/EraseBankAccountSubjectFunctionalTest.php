<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Backoffice\BankAccount;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Erpify\Backoffice\Bank\Domain\Entity\Bank;
use Erpify\Backoffice\BankAccount\Application\EraseBankAccountSubject;
use Erpify\Backoffice\BankAccount\Application\SubjectStanding;
use Erpify\Backoffice\BankAccount\Domain\Entity\BankAccount;
use Erpify\Backoffice\BankAccount\Domain\Exception\BankAccountHasLiveEvidence;
use Erpify\Backoffice\BankAccount\Infrastructure\Persistence\DbalBankAccountHistory;
use Erpify\Shared\Crypto\Application\EnvelopeEncryptor;
use Erpify\Shared\Crypto\Domain\DestroyReason;
use Erpify\Shared\Crypto\Domain\EncryptionScopeId;
use Erpify\Shared\Uuid\Domain\Uuid;
use Erpify\Tests\Double\Tenancy\FixedTenantContext;
use Erpify\Tests\Functional\SeatsAnOrganization;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * End-to-end lock for GDPR subject erasure against a real Postgres: erasing a bank-account subject removes
 * the live record and destroys its encryption key, so the append-only audit rows survive but their PII is
 * unreadable; a `GDPR_SUBJECT_ERASED` security entry records it; a re-run is a no-op; and the actor-erasure
 * locus (`actor_erased`) is never touched (ADR D15 — distinct GDPR triggers).
 *
 * Runs inside a transaction that is always rolled back, so nothing escapes the shared dev database.
 *
 * @internal
 */
#[CoversClass(EraseBankAccountSubject::class)]
#[CoversClass(DbalBankAccountHistory::class)]
final class EraseBankAccountSubjectFunctionalTest extends KernelTestCase
{
    use PlantsLoggedBankAccounts;
    use SeatsAnOrganization;

    public function testErasingASubjectShredsItsAuditPiiWhileTheRowsSurvive(): void
    {
        $this->inRolledBackTransaction(function (EntityManagerInterface $em, Connection $connection): void {
            $bankId = Uuid::generate();
            $token = \strtoupper(\substr(\str_replace('-', '', $bankId), 0, 8));
            $em->persist(Bank::create($bankId, FixedTenantContext::ORGANIZATION_ID, 'Bank ' . $bankId, 'BNK' . $token));
            $em->flush();

            $accountId = Uuid::generate();
            $this->plantLoggedAccount($em, $accountId, FixedTenantContext::ORGANIZATION_ID, $bankId);

            $scope = 'BankAccount:' . $accountId;
            $changeRowsBefore = $this->countChangeRows($connection, $accountId);
            $this->assertGreaterThan(0, $changeRowsBefore, 'the create write was captured');
            $this->assertSame(1, $this->liveKeys($connection, $scope), 'a DEK was minted for the subject');

            $result = $this->eraser()->execute($accountId);

            $this->assertTrue($result->liveRecordErased);
            $this->assertTrue($result->keyDestroyed);
            $this->assertSame(0, $this->bankAccountRows($connection, $accountId), 'the live record is gone');
            $this->assertSame(
                $changeRowsBefore + 1,
                $this->countChangeRows($connection, $accountId),
                'append-only: the surviving rows grow by the captured BANK_ACCOUNT_DELETED snapshot',
            );
            $this->assertSame(0, $this->liveKeys($connection, $scope), 'the DEK is destroyed');
            $this->assertSame(1, $this->subjectErasedRows($connection, $scope), 'the erasure self-audits once');
            $this->assertFalse(
                $this->hasEvidencelessDestroyedKey($connection, $scope),
                'reconciliation: the destroyed key commits with its GDPR_SUBJECT_ERASED evidence row',
            );
            $this->assertFalse(
                $this->createRowActorErased($connection, $accountId),
                'subject erasure never touches the actor-erasure locus',
            );

            $rerun = $this->eraser()->execute($accountId);

            $this->assertSame(SubjectStanding::NothingLeft, $rerun->standing, 'it held it, and nothing is left');
            $this->assertFalse($rerun->liveRecordErased, 'idempotent: nothing left to remove');
            $this->assertFalse($rerun->keyDestroyed, 'idempotent: the key is already gone');
            $this->assertSame(1, $this->subjectErasedRows($connection, $scope), 'a no-op re-run does not self-audit');
        });
    }

    public function testErasingAnIdThatNamesNothingWritesNoTombstoneAndNoEvidence(): void
    {
        $this->inRolledBackTransaction(function (EntityManagerInterface $em, Connection $connection): void {
            $accountId = Uuid::generate();
            $scope = 'BankAccount:' . $accountId;
            $this->assertSame(0, $this->keystoreRows($connection, $scope));

            $result = $this->eraser()->execute($accountId);

            $this->assertSame(SubjectStanding::NeverHeld, $result->standing);
            $this->assertFalse($result->liveRecordErased);
            $this->assertFalse($result->keyDestroyed);
            $this->assertFalse($result->erasedAnything(), 'a mistyped but well-formed id erases nothing');
            $this->assertNull($em->find(BankAccount::class, $accountId), 'there never was a live record');
            $this->assertSame(0, $this->keystoreRows($connection, $scope), 'no tombstone is written for it');
            $this->assertSame(0, $this->subjectErasedRows($connection, $scope), 'and no evidence row either');
        });
    }

    public function testErasingASubjectWhoseRecordIsGoneButWhoseKeyIsLiveStillShredsIt(): void
    {
        $this->inRolledBackTransaction(function (EntityManagerInterface $em, Connection $connection): void {
            $bankId = Uuid::generate();
            $token = \strtoupper(\substr(\str_replace('-', '', $bankId), 0, 8));
            $em->persist(Bank::create($bankId, FixedTenantContext::ORGANIZATION_ID, 'Bank ' . $bankId, 'BNK' . $token));
            $em->flush();

            $accountId = Uuid::generate();
            $this->plantLoggedAccount($em, $accountId, FixedTenantContext::ORGANIZATION_ID, $bankId);

            $scope = 'BankAccount:' . $accountId;
            $this->assertSame(1, $this->liveKeys($connection, $scope));
            $connection->executeStatement('DELETE FROM bank_account WHERE id = :id', ['id' => $accountId]);
            $em->clear();

            $result = $this->eraser()->execute($accountId);

            $this->assertFalse($result->liveRecordErased);
            $this->assertTrue($result->keyDestroyed, 'a key that outlived its record is still shredded');
            $this->assertSame(1, $this->subjectErasedRows($connection, $scope), 'the shredding carries its evidence');
            $this->assertFalse($this->hasEvidencelessDestroyedKey($connection, $scope));

            $rerun = $this->eraser()->execute($accountId);

            $this->assertFalse($rerun->keyDestroyed, 'idempotent: the tombstone is already there');
            $this->assertSame(1, $this->subjectErasedRows($connection, $scope));
        });
    }

    public function testAnUpperCaseIdErasesTheLiveRecordAndShredsTheKeyUnderTheLowercaseScope(): void
    {
        $this->inRolledBackTransaction(function (EntityManagerInterface $em, Connection $connection): void {
            $bankId = Uuid::generate();
            $token = \strtoupper(\substr(\str_replace('-', '', $bankId), 0, 8));
            $em->persist(Bank::create($bankId, FixedTenantContext::ORGANIZATION_ID, 'Bank ' . $bankId, 'BNK' . $token));
            $em->flush();

            $accountId = Uuid::generate();
            $this->plantLoggedAccount($em, $accountId, FixedTenantContext::ORGANIZATION_ID, $bankId);

            $scope = 'BankAccount:' . $accountId;
            $this->assertSame(1, $this->liveKeys($connection, $scope));

            $result = $this->eraser()->execute(\strtoupper($accountId));

            $this->assertTrue($result->liveRecordErased);
            $this->assertTrue($result->keyDestroyed);
            $this->assertSame($scope, $result->encryptionScopeId, 'the result names the canonical scope');
            $this->assertSame(0, $this->bankAccountRows($connection, $accountId));
            $this->assertSame(0, $this->liveKeys($connection, $scope), 'the lowercase-scope key is gone');
            $this->assertSame(1, $this->subjectErasedRows($connection, $scope), 'the evidence names that scope');
            $this->assertSame(0, $this->keystoreRows($connection, 'BankAccount:' . \strtoupper($accountId)));
            $this->assertFalse($this->hasEvidencelessDestroyedKey($connection, $scope));
        });
    }

    public function testAnUpperCaseIdStillShredsAKeyWhoseRecordIsAlreadyGone(): void
    {
        $this->inRolledBackTransaction(function (EntityManagerInterface $em, Connection $connection): void {
            $bankId = Uuid::generate();
            $token = \strtoupper(\substr(\str_replace('-', '', $bankId), 0, 8));
            $em->persist(Bank::create($bankId, FixedTenantContext::ORGANIZATION_ID, 'Bank ' . $bankId, 'BNK' . $token));
            $em->flush();

            $accountId = Uuid::generate();
            $this->plantLoggedAccount($em, $accountId, FixedTenantContext::ORGANIZATION_ID, $bankId);

            $scope = 'BankAccount:' . $accountId;
            $connection->executeStatement('DELETE FROM bank_account WHERE id = :id', ['id' => $accountId]);
            $em->clear();
            $this->assertSame(1, $this->liveKeys($connection, $scope));

            $result = $this->eraser()->execute(\strtoupper($accountId));

            $this->assertFalse($result->liveRecordErased);
            $this->assertTrue($result->keyDestroyed, 'the lowercase scope is found whatever the spelling of the id');
            $this->assertSame(0, $this->liveKeys($connection, $scope));
            $this->assertSame(1, $this->subjectErasedRows($connection, $scope));
        });
    }

    public function testAReconciliationCrossCheckDetectsADestroyedKeyMissingItsEvidence(): void
    {
        $this->inRolledBackTransaction(function (EntityManagerInterface $em, Connection $connection): void {
            $bankId = Uuid::generate();
            $token = \strtoupper(\substr(\str_replace('-', '', $bankId), 0, 8));
            $em->persist(Bank::create($bankId, FixedTenantContext::ORGANIZATION_ID, 'Bank ' . $bankId, 'BNK' . $token));
            $em->flush();

            $accountId = Uuid::generate();
            $this->plantLoggedAccount($em, $accountId, FixedTenantContext::ORGANIZATION_ID, $bankId);

            $scope = 'BankAccount:' . $accountId;
            $this->assertSame(1, $this->liveKeys($connection, $scope), 'a DEK was minted for the subject');

            // Destroy the key WITHOUT the self-audit — the exact divergence a compliance reconciliation exists
            // to catch (the atomic erase use case can never produce it; a manual repair or a future bug could).
            $this->encryptor()->destroyScope(EncryptionScopeId::forBankAccount($accountId), DestroyReason::Erasure);

            $this->assertSame(0, $this->liveKeys($connection, $scope), 'the DEK is destroyed');
            $this->assertSame(0, $this->subjectErasedRows($connection, $scope), 'no evidence row was written');
            $this->assertTrue(
                $this->hasEvidencelessDestroyedKey($connection, $scope),
                'reconciliation detects a destroyed key with no GDPR_SUBJECT_ERASED evidence',
            );
        });
    }

    public function testASubjectWhoseAccountHoldsLiveEvidenceIsRefusedAndNothingChanges(): void
    {
        $this->inRolledBackTransaction(function (EntityManagerInterface $em, Connection $connection): void {
            $accountId = $this->accountWithEvidenceIn($em, $connection, 'ready');
            $scope = 'BankAccount:' . $accountId;

            try {
                $this->eraser()->execute($accountId);
                $this->fail('Expected BankAccountHasLiveEvidence.');
            } catch (BankAccountHasLiveEvidence $bankAccountHasLiveEvidence) {
                $this->assertSame(['liveDocuments' => 1], $bankAccountHasLiveEvidence->context());
            }

            $this->assertSame(1, $this->bankAccountRows($connection, $accountId), 'nothing is removed on a refusal');
            $this->assertSame(1, $this->liveKeys($connection, $scope), 'and the key is not destroyed');
            $this->assertSame(0, $this->subjectErasedRows($connection, $scope), 'and no erasure is recorded');
        });
    }

    public function testASubjectWhoseEvidenceIsAllErasedIsErasedWithItsLinks(): void
    {
        $this->inRolledBackTransaction(function (EntityManagerInterface $em, Connection $connection): void {
            $accountId = $this->accountWithEvidenceIn($em, $connection, 'erased');

            $result = $this->eraser()->execute($accountId);

            $this->assertTrue($result->liveRecordErased);
            $this->assertTrue($result->keyDestroyed);
            $this->assertSame(
                0,
                $connection->executeQuery(
                    'SELECT id FROM bank_account_evidence WHERE bank_account_id = :id',
                    ['id' => $accountId],
                )->rowCount(),
                'the links go with the account once every document is erased',
            );
        });
    }

    /**
     * A bank account holding one piece of evidence whose document is in `$documentState`. Rows are planted with SQL:
     * the subject under test is the erasure, not the attach.
     */
    private function accountWithEvidenceIn(
        EntityManagerInterface $em,
        Connection $connection,
        string $documentState,
    ): string {
        $bankId = Uuid::generate();
        $token = \strtoupper(\substr(\str_replace('-', '', $bankId), 0, 8));
        $em->persist(Bank::create($bankId, FixedTenantContext::ORGANIZATION_ID, 'Bank ' . $bankId, 'BNK' . $token));
        $em->flush();

        $accountId = Uuid::generate();
        $this->plantLoggedAccount($em, $accountId, FixedTenantContext::ORGANIZATION_ID, $bankId);

        $documentId = Uuid::generate();
        $connection->executeStatement(
            'INSERT INTO document_series (id, organization_id, created_at) VALUES (:id, :organization, NOW())',
            ['id' => $documentId, 'organization' => FixedTenantContext::ORGANIZATION_ID],
        );
        $connection->executeStatement(
            'INSERT INTO document (id, organization_id, scope_id, series_id, uploader_id, state, digest, size_bytes, '
            . 'retention_reason, legal_basis, next_scan_at, created_at, updated_at) '
            . "VALUES (:id, :organization, :scope, :id, :uploader, :state, :digest, 5, 'contract-execution', "
            . "'legitimate-interests', NOW(), NOW(), NOW())",
            [
                'id' => $documentId,
                'organization' => FixedTenantContext::ORGANIZATION_ID, 'scope' => Uuid::generate(),
                'uploader' => Uuid::generate(),
                'state' => $documentState,
                'digest' => \str_repeat('b', 64),
            ],
        );
        $connection->executeStatement(
            'INSERT INTO bank_account_evidence (id, organization_id, bank_account_id, document_id, kind, attached_at) '
            . "VALUES (:id, :organization, :account, :document, 'ownership-certificate', NOW())",
            [
                'id' => Uuid::generate(),
                'organization' => FixedTenantContext::ORGANIZATION_ID,
                'account' => $accountId,
                'document' => $documentId,
            ],
        );

        return $accountId;
    }

    private function eraser(): EraseBankAccountSubject
    {
        $eraser = self::getContainer()->get(EraseBankAccountSubject::class);
        $this->assertInstanceOf(EraseBankAccountSubject::class, $eraser);

        return $eraser;
    }

    private function encryptor(): EnvelopeEncryptor
    {
        $encryptor = self::getContainer()->get(EnvelopeEncryptor::class);
        $this->assertInstanceOf(EnvelopeEncryptor::class, $encryptor);

        return $encryptor;
    }

    /**
     * @param callable(EntityManagerInterface, Connection): void $work
     */
    private function inRolledBackTransaction(callable $work): void
    {
        self::bootKernel();
        $this->enterOrganization();

        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $this->assertInstanceOf(EntityManagerInterface::class, $entityManager);

        $connection = $entityManager->getConnection();
        $connection->beginTransaction();

        try {
            $work($entityManager, $connection);
        } finally {
            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }

            $this->forgetLoggedAccounts($connection);
        }
    }

    private function countChangeRows(Connection $connection, string $resourceId): int
    {
        return $this->countRows(
            $connection,
            "SELECT COUNT(*) FROM audit_log WHERE level = 'change' AND resource_id = :id",
            ['id' => $resourceId],
        );
    }

    private function bankAccountRows(Connection $connection, string $id): int
    {
        return $this->countRows($connection, 'SELECT COUNT(*) FROM bank_account WHERE id = :id', ['id' => $id]);
    }

    private function liveKeys(Connection $connection, string $scope): int
    {
        return $this->countRows(
            $connection,
            'SELECT COUNT(*) FROM dek_keystore WHERE encryption_scope_id = :scope AND destroyed_at IS NULL',
            ['scope' => $scope],
        );
    }

    private function keystoreRows(Connection $connection, string $scope): int
    {
        return $this->countRows(
            $connection,
            'SELECT COUNT(*) FROM dek_keystore WHERE encryption_scope_id = :scope',
            ['scope' => $scope],
        );
    }

    private function subjectErasedRows(Connection $connection, string $scope): int
    {
        return $this->countRows(
            $connection,
            "SELECT COUNT(*) FROM audit_log WHERE level = 'security' AND action = 'GDPR_SUBJECT_ERASED' "
            . "AND metadata->>'encryption_scope_id' = :scope",
            ['scope' => $scope],
        );
    }

    private function createRowActorErased(Connection $connection, string $accountId): bool
    {
        $value = $connection->fetchOne(
            "SELECT actor_erased FROM audit_log WHERE resource_id = :id AND action = 'BANK_ACCOUNT_CREATED'",
            ['id' => $accountId],
        );

        return \in_array($value, [true, 't', '1', 1], true);
    }

    private function hasEvidencelessDestroyedKey(Connection $connection, string $scope): bool
    {
        $divergent = $this->countRows(
            $connection,
            'SELECT COUNT(*) FROM dek_keystore k WHERE k.encryption_scope_id = :scope AND k.destroyed_at IS NOT NULL '
            . "AND NOT EXISTS (SELECT 1 FROM audit_log a WHERE a.level = 'security' "
            . "AND a.action = 'GDPR_SUBJECT_ERASED' AND a.metadata->>'encryption_scope_id' = k.encryption_scope_id)",
            ['scope' => $scope],
        );

        return $divergent > 0;
    }

    /**
     * @param array<string, string> $params
     */
    private function countRows(Connection $connection, string $sql, array $params): int
    {
        $count = $connection->fetchOne($sql, $params);
        $this->assertIsNumeric($count);

        return (int) $count;
    }
}
