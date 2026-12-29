<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Documents\Document;

use Doctrine\DBAL\Driver\Exception as DriverException;
use Doctrine\DBAL\Exception as DbalException;
use Erpify\Documents\Document\Application\AppendCustody;
use Erpify\Documents\Document\Application\PurgeUserDocumentReferences;
use Erpify\Documents\Document\Application\Upload\ClaimUpload;
use Erpify\Documents\Document\Application\Upload\Command\DeclareUploadCommand;
use Erpify\Documents\Document\Application\Upload\Command\UploadEvidenceCommand;
use Erpify\Documents\Document\Application\Upload\DeclareUpload;
use Erpify\Documents\Document\Domain\CustodyEvent;
use Erpify\Documents\Document\Domain\DocumentState;
use Erpify\Documents\Document\Domain\Exception\UploadGone;
use Erpify\Documents\Document\Domain\FilenameSubmission;
use Erpify\Documents\Document\Domain\Repository\UploadIntentRepository;
use Erpify\Documents\Document\Domain\Scanning\DocumentScanLeases;
use Erpify\Documents\Document\Domain\Scanning\ScanClaim;
use Erpify\Documents\Document\Domain\Upload\LegalBasis;
use Erpify\Documents\Document\Domain\Upload\RetentionReason;
use Erpify\Documents\Document\Domain\Upload\UploadIntentState;
use Erpify\Documents\Document\Infrastructure\Persistence\Doctrine\DbalDocumentCustodyActorPersonReferences;
use Erpify\Documents\Document\Infrastructure\Persistence\Doctrine\DbalDocumentUploaderPersonReferences;
use Erpify\Documents\Document\Infrastructure\Persistence\Doctrine\DbalUploadIntentActorPersonReferences;
use Erpify\Shared\Persistence\Application\TransactionManager;
use Erpify\Shared\Privacy\Application\PersonReferenceSource;
use Erpify\Shared\Tenancy\Application\OrganizationScope;
use Erpify\Shared\Tenancy\Infrastructure\Dbal\EachOrganization;
use Erpify\Shared\Tenancy\Infrastructure\ScopedTenantContext;
use Erpify\Shared\Tenancy\Infrastructure\ScopedTenantOrganizationScope;
use Erpify\Shared\Uuid\Domain\Uuid;
use Erpify\Tests\Double\Tenancy\FixedTenantContext;
use Erpify\Tests\Functional\SeatsAnOrganization;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Transactions opened for one organization after another in one process, as a sweep does, and the few acts of Documents
 * that reach the rows of every organization, all on the application's own connection and under its policies.
 *
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 */
#[CoversClass(AppendCustody::class)]
#[CoversClass(ClaimUpload::class)]
#[CoversClass(DbalDocumentCustodyActorPersonReferences::class)]
#[CoversClass(DbalDocumentUploaderPersonReferences::class)]
#[CoversClass(DbalUploadIntentActorPersonReferences::class)]
#[CoversClass(DeclareUpload::class)]
#[CoversClass(EachOrganization::class)]
#[CoversClass(PurgeUserDocumentReferences::class)]
#[CoversClass(ScopedTenantOrganizationScope::class)]
final class DocumentsAcrossOrganizationsFunctionalTest extends KernelTestCase
{
    use PlantsNamedDocuments;
    use PlantsUploadIntents;
    use SeatsAnOrganization;

    private const string MINE = FixedTenantContext::ORGANIZATION_ID;

    private const string THEIRS = FixedTenantContext::OTHER_ORGANIZATION_ID;

    #[Override]
    protected function setUp(): void
    {
        self::bootKernel();
        $this->emptyDocumentTables();
        $this->connection()->executeStatement('DELETE FROM upload_intent');
        $this->seatOrganization(self::MINE);
        $this->seatOrganization(self::THEIRS);
        $this->service(ScopedTenantContext::class)->enter(null);
    }

    protected function tearDown(): void
    {
        $this->connection()->executeStatement('DELETE FROM upload_intent');
        parent::tearDown();
    }

    #[Test]
    public function aTransitionAndItsCustodyRowCommitTogetherForOneOrganizationAfterAnother(): void
    {
        $mine = $this->plantScannable(self::MINE);
        $theirs = $this->plantScannable(self::THEIRS);

        foreach ([self::MINE => $mine, self::THEIRS => $theirs] as $organizationId => $documentId) {
            $this->within($organizationId, fn (): bool => $this->claimAndRecord($organizationId, $documentId));
        }

        foreach ([self::MINE => $mine, self::THEIRS => $theirs] as $organizationId => $documentId) {
            $this->assertSame('scanning', $this->documentRow($documentId)['state']);
            $this->assertSame($organizationId, $this->connection()->fetchOne(
                'SELECT organization_id FROM document_custody WHERE document_id = CAST(:id AS UUID)',
                ['id' => $documentId],
            ));
        }

        $this->assertNull($this->service(ScopedTenantContext::class)->organizationIdIfAny());
    }

    #[Test]
    public function aTransactionThatFailsLeavesNeitherRowAndTheNextOrganizationIsServed(): void
    {
        $mine = $this->plantScannable(self::MINE);
        $theirs = $this->plantScannable(self::THEIRS);

        try {
            $this->within(self::MINE, function () use ($mine): bool {
                if ($this->claimAndRecord(self::MINE, $mine)) {
                    throw new RuntimeException('the transaction fails after both writes');
                }

                return false;
            });
            $this->fail('the fault reaches the caller');
        } catch (RuntimeException) {
            $this->addToAssertionCount(1);
        }

        $this->assertNull($this->service(ScopedTenantContext::class)->organizationIdIfAny());
        $this->within(self::THEIRS, fn (): bool => $this->claimAndRecord(self::THEIRS, $theirs));

        $this->assertSame('received', $this->documentRow($mine)['state']);
        $this->assertSame(0, $this->custodyCount($mine));
        $this->assertSame('scanning', $this->documentRow($theirs)['state']);
        $this->assertSame(1, $this->custodyCount($theirs));
    }

    #[Test]
    public function workForOneOrganizationNeitherSeesNorWritesTheRowsOfAnother(): void
    {
        $theirs = $this->plantScannable(self::THEIRS);

        // The statement says the right organization for the row and the connection is held to the other one.
        $this->assertNull($this->within(self::MINE, fn (): mixed => $this->service(DocumentScanLeases::class)->claim(
            self::THEIRS,
            $theirs,
        )));

        try {
            $this->within(self::MINE, fn (): int|string => $this->application()->executeStatement(
                'INSERT INTO document_custody (id, organization_id, document_id, seq, event, created_at) '
                . "VALUES (:id, :organization, :document, 1, 'scan_claimed', NOW())",
                ['id' => Uuid::generate(), 'organization' => self::THEIRS, 'document' => $theirs],
            ));
            $this->fail('a custody row for another organization is refused');
        } catch (DbalException $dbalException) {
            $previous = $dbalException->getPrevious();
            $this->assertInstanceOf(DriverException::class, $previous);
            $this->assertSame('42501', $previous->getSQLState());
        }
    }

    #[Test]
    public function erasingAPersonReachesTheRowsOfEveryOrganizationWithNobodyInContext(): void
    {
        $person = Uuid::generate();
        $bystander = Uuid::generate();

        foreach ([self::MINE, self::THEIRS] as $organizationId) {
            $documentId = $this->plantDocument($person, organizationId: $organizationId);
            $this->plantCustody($documentId, 1, $person, $organizationId);
            $this->plantCustody($documentId, 2, $bystander, $organizationId);
            $this->plantIntent($person, UploadIntentState::Declared, claimed: false, organizationId: $organizationId);
        }

        foreach ($this->personReferences() as $references) {
            $this->assertContains($person, $references->retainedPersonIds(), $references::class);
        }

        $erased = $this->service(TransactionManager::class)->transactional(
            fn (): int => $this->service(PurgeUserDocumentReferences::class)->eraseReferencesTo($person)->total(),
        );

        $this->assertSame(6, $erased, 'an upload, a document and a custody row in each organization');

        foreach ($this->personReferences() as $references) {
            $this->assertNotContains($person, $references->retainedPersonIds(), $references::class);
        }

        $this->assertContains(
            $bystander,
            $this->service(DbalDocumentCustodyActorPersonReferences::class)->retainedPersonIds(),
        );
    }

    #[Test]
    public function theCapThatProtectsTheInstallationCountsEveryOrganizationsStreams(): void
    {
        $actor = Uuid::generate();
        $this->plantIntent($actor, UploadIntentState::Streaming, organizationId: self::MINE);
        $this->plantIntent($actor, UploadIntentState::Streaming, organizationId: self::THEIRS);
        $intents = $this->service(UploadIntentRepository::class);
        $now = $intents->now();

        $this->within(self::MINE, function () use ($intents, $actor, $now): void {
            $streams = $intents->liveStreams(self::MINE, $actor, $now);
            $this->assertSame(
                [2, 1, 2],
                [$streams->ofPerson, $streams->ofOrganization, $streams->ofInstallation],
            );
        });
    }

    #[Test]
    public function aRetryAfterASwitchOfOrganizationIsAFirstUploadThereAndTheOldOneIsGone(): void
    {
        $actor = Uuid::generate();
        $command = new DeclareUploadCommand(
            size: 10,
            sha256: \hash('sha256', '0123456789'),
            idempotencyKey: 'one-key-for-two-organizations',
            retentionReason: RetentionReason::ContractExecution,
            legalBasis: LegalBasis::LegitimateInterests,
        );
        $declare = fn (): ?string => $this->service(DeclareUpload::class)->declare($command, $actor)->intentId();

        $first = $this->scope()->within(self::MINE, $declare);
        $second = $this->scope()->within(self::THEIRS, $declare);

        $this->assertNotSame($first, $second, 'the key was never used in the second organization');
        $this->assertSame($first, $this->scope()->within(self::MINE, $declare), 'and still names the first one there');

        $this->expectException(UploadGone::class);
        $body = \fopen('php://memory', 'r');
        $this->assertIsResource($body);
        $this->scope()->within(
            self::THEIRS,
            fn (): mixed => $this->service(ClaimUpload::class)->claim(new UploadEvidenceCommand(
                (string) $first,
                $actor,
                10,
                FilenameSubmission::fromQueryValues(['plan.pdf']),
                $body,
            )),
        );
    }

    /**
     * @return list<PersonReferenceSource>
     */
    private function personReferences(): array
    {
        return [
            $this->service(DbalDocumentCustodyActorPersonReferences::class),
            $this->service(DbalDocumentUploaderPersonReferences::class),
            $this->service(DbalUploadIntentActorPersonReferences::class),
        ];
    }

    private function claimAndRecord(string $organizationId, string $documentId): bool
    {
        $this->assertInstanceOf(
            ScanClaim::class,
            $this->service(DocumentScanLeases::class)->claim($organizationId, $documentId),
        );
        $this->service(AppendCustody::class)->append($documentId, CustodyEvent::ScanClaimed, null);

        return true;
    }

    /**
     * @template T
     *
     * @param callable(): T $work
     *
     * @return T what the work answered, from one transaction opened for that organization
     */
    private function within(string $organizationId, callable $work): mixed
    {
        return $this->scope()->within(
            $organizationId,
            fn (): mixed => $this->service(TransactionManager::class)->transactional($work),
        );
    }

    private function scope(): OrganizationScope
    {
        return $this->service(OrganizationScope::class);
    }

    /** The scan's own facts name no actor, which {@see custodyRows()} requires. */
    private function custodyCount(string $documentId): int
    {
        return $this->intOf($this->connection()->fetchOne(
            'SELECT COUNT(*) FROM document_custody WHERE document_id = CAST(:id AS UUID)',
            ['id' => $documentId],
        ));
    }

    private function plantScannable(string $organizationId): string
    {
        $documentId = $this->plantDocument(Uuid::generate(), DocumentState::Received, organizationId: $organizationId);
        $this->connection()->executeStatement(
            "UPDATE document SET promoted_at = NOW(), next_scan_at = NOW() - INTERVAL '1 minute' "
            . 'WHERE id = CAST(:id AS UUID)',
            ['id' => $documentId],
        );

        return $documentId;
    }
}
