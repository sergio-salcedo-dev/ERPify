<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Shared\Audit;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Erpify\Shared\Audit\Infrastructure\Persistence\DbalSubjectErasureReconciler;
use Erpify\Shared\Crypto\Application\WrappedDek;
use Erpify\Shared\Crypto\Domain\DestroyReason;
use Erpify\Shared\Crypto\Domain\EncryptionScopeId;
use Erpify\Shared\Crypto\Infrastructure\Persistence\DbalKeystore;
use Erpify\Shared\Uuid\Domain\Uuid;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * End-to-end lock for the GDPR subject-erasure reconciliation against a real Postgres: a destroyed key
 * without a `GDPR_SUBJECT_ERASED` entry surfaces as an integrity divergence, while a destroyed key with its
 * evidence — and a still-live key — do not.
 *
 * Runs inside a transaction that is always rolled back, so nothing escapes the shared dev database; scopes
 * are asserted by containment, immune to any other rows in the shared tables.
 *
 * @internal
 */
#[CoversClass(DbalSubjectErasureReconciler::class)]
final class SubjectErasureReconcilerFunctionalTest extends KernelTestCase
{
    public function testItReportsOnlyDestroyedKeysThatLackErasureEvidence(): void
    {
        $this->inRolledBackTransaction(function (Connection $connection): void {
            $keystore = new DbalKeystore($connection);

            $orphan = EncryptionScopeId::forBankAccount(Uuid::generate());  // destroyed, no evidence
            $reconciled = EncryptionScopeId::forBankAccount(Uuid::generate()); // destroyed, with evidence
            $live = EncryptionScopeId::forBankAccount(Uuid::generate());     // never destroyed

            foreach ([$orphan, $reconciled, $live] as $scope) {
                $keystore->store($scope, new WrappedDek('wrapped', 1));
            }

            $keystore->destroy($orphan, DestroyReason::Erasure);
            $keystore->destroy($reconciled, DestroyReason::Erasure);
            $this->seedErasureEvidence($connection, $reconciled);

            $unreconciled = (new DbalSubjectErasureReconciler($connection))->unreconciledScopes();

            $this->assertContains($orphan->toString(), $unreconciled, 'a destroyed key with no evidence diverges');
            $this->assertNotContains($reconciled->toString(), $unreconciled, 'a destroyed key with evidence is clean');
            $this->assertNotContains($live->toString(), $unreconciled, 'a live key is not an erasure at all');
        });
    }

    /**
     * A second factor's key retired by a disable or a reset erased nobody, so it owes no evidence; the same kind of
     * scope destroyed by an erasure still does, and so does any other scope that carries the retired label.
     */
    public function testItIgnoresARetiredCredentialButNotAnErasureOfTheSameKindOfScope(): void
    {
        $this->inRolledBackTransaction(function (Connection $connection): void {
            $keystore = new DbalKeystore($connection);

            $retired = EncryptionScopeId::of(EncryptionScopeId::SECOND_FACTOR_TYPE, Uuid::generate());
            $erased = EncryptionScopeId::of(EncryptionScopeId::SECOND_FACTOR_TYPE, Uuid::generate());
            $mislabelled = EncryptionScopeId::forBankAccount(Uuid::generate());

            $keystore->destroy($retired, DestroyReason::CredentialRetired);
            $keystore->destroy($erased, DestroyReason::Erasure);
            $keystore->destroy($mislabelled, DestroyReason::CredentialRetired);

            $unreconciled = (new DbalSubjectErasureReconciler($connection))->unreconciledScopes();

            $this->assertNotContains($retired->toString(), $unreconciled, 'a retired credential erased nobody');
            $this->assertContains($erased->toString(), $unreconciled, 'an erasure still answers to its evidence');
            $this->assertContains($mislabelled->toString(), $unreconciled, 'the label alone excuses no other scope');
        });
    }

    public function testItIgnoresAbortedUploadAndDocumentScopeTombstones(): void
    {
        $this->inRolledBackTransaction(function (Connection $connection): void {
            $keystore = new DbalKeystore($connection);

            $abortedUpload = EncryptionScopeId::forBankAccount(Uuid::generate());
            $erasedDocument = EncryptionScopeId::forDocument(Uuid::generate());
            $abortedDocument = EncryptionScopeId::forDocument(Uuid::generate());
            $orphan = EncryptionScopeId::forBankAccount(Uuid::generate());

            $keystore->destroy($abortedUpload, DestroyReason::AbortedUpload);
            $keystore->destroy($erasedDocument, DestroyReason::Erasure);
            $keystore->destroy($abortedDocument, DestroyReason::AbortedUpload);
            $keystore->destroy($orphan, DestroyReason::Erasure);

            $unreconciled = (new DbalSubjectErasureReconciler($connection))->unreconciledScopes();

            $this->assertContains($orphan->toString(), $unreconciled, 'the control still alarms');
            $this->assertNotContains($abortedUpload->toString(), $unreconciled, 'an aborted write erased nothing');
            $this->assertNotContains($erasedDocument->toString(), $unreconciled, 'documents reconcile elsewhere');
            $this->assertNotContains($abortedDocument->toString(), $unreconciled);
        });
    }

    private function seedErasureEvidence(Connection $connection, EncryptionScopeId $scope): void
    {
        $connection->executeStatement(
            'INSERT INTO audit_log '
            . '(id, level, action, actor_type, correlation_id, metadata, actor_erased, resource_erased, occurred_on) '
            . "VALUES (CAST(:id AS UUID), 'security', 'GDPR_SUBJECT_ERASED', 'system', "
            . 'CAST(:correlationId AS UUID), CAST(:metadata AS JSONB), FALSE, FALSE, NOW())',
            [
                'id' => Uuid::generate(),
                'correlationId' => Uuid::generate(),
                'metadata' => \json_encode(['encryption_scope_id' => $scope->toString()], JSON_THROW_ON_ERROR),
            ],
        );
    }

    private function inRolledBackTransaction(callable $work): void
    {
        self::bootKernel();

        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $this->assertInstanceOf(EntityManagerInterface::class, $entityManager);

        $connection = $entityManager->getConnection();
        $connection->beginTransaction();

        try {
            $work($connection);
        } finally {
            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }
        }
    }
}
