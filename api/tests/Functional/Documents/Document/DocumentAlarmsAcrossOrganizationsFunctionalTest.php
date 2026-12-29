<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Documents\Document;

use Doctrine\DBAL\Connection;
use Erpify\Documents\Document\Application\Erasure\ReplayErasure;
use Erpify\Documents\Document\Domain\DocumentState;
use Erpify\Documents\Document\Domain\Erasure\DerivativeReleaseBacklog;
use Erpify\Documents\Document\Domain\Storage\DocumentStorage;
use Erpify\Documents\Document\Infrastructure\Cli\ReplayErasureLedgerCommand;
use Erpify\Documents\Document\Infrastructure\Messenger\Maintenance\ReportDocumentScansHandler;
use Erpify\Documents\Document\Infrastructure\Messenger\Maintenance\ReportDocumentScansMessage;
use Erpify\Documents\Document\Infrastructure\Messenger\Maintenance\ReportDocumentStorageHandler;
use Erpify\Documents\Document\Infrastructure\Messenger\Maintenance\ReportDocumentStorageMessage;
use Erpify\Documents\Document\Infrastructure\Messenger\Maintenance\ReportTombstonedDocumentsHandler;
use Erpify\Documents\Document\Infrastructure\Messenger\Maintenance\ReportTombstonedDocumentsMessage;
use Erpify\Documents\Document\Infrastructure\Persistence\Doctrine\DbalDerivativeReleaseBacklog;
use Erpify\Shared\Clock\Domain\SystemClock;
use Erpify\Shared\Crypto\Application\EnvelopeEncryptor;
use Erpify\Shared\Crypto\Domain\DestroyReason;
use Erpify\Shared\Crypto\Domain\EncryptionScopeId;
use Erpify\Shared\Tenancy\Infrastructure\ScopedTenantContext;
use Erpify\Shared\Uuid\Domain\Uuid;
use Erpify\Tests\Double\Erasure\FakeErasureLedger;
use Erpify\Tests\Double\Tenancy\FixedTenantContext;
use Erpify\Tests\Functional\SeatsAnOrganization;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * What a worker or a console run answers about the documents of the whole installation, with nobody in context and one
 * document in each of two organizations.
 *
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 */
#[CoversClass(DbalDerivativeReleaseBacklog::class)]
#[CoversClass(ReplayErasure::class)]
#[CoversClass(ReplayErasureLedgerCommand::class)]
#[CoversClass(ReportDocumentScansHandler::class)]
#[CoversClass(ReportDocumentStorageHandler::class)]
#[CoversClass(ReportTombstonedDocumentsHandler::class)]
final class DocumentAlarmsAcrossOrganizationsFunctionalTest extends KernelTestCase
{
    use PlantsNamedDocuments;
    use SeatsAnOrganization;

    private const string MINE = FixedTenantContext::ORGANIZATION_ID;

    private const string THEIRS = FixedTenantContext::OTHER_ORGANIZATION_ID;

    #[Override]
    protected function setUp(): void
    {
        self::bootKernel();
        FakeErasureLedger::reset();
        $this->emptyDocumentTables();
        $this->seatOrganization(self::MINE);
        $this->seatOrganization(self::THEIRS);
        $this->service(ScopedTenantContext::class)->enter(null);
    }

    protected function tearDown(): void
    {
        FakeErasureLedger::reset();
        parent::tearDown();
    }

    #[Test]
    public function theLedgerIsReplayedOverEveryOrganizationInOneRun(): void
    {
        $documents = [$this->plantFor(self::MINE), $this->plantFor(self::THEIRS)];

        foreach ([...\array_column($documents, 'scope'), Uuid::generate()] as $scope) {
            FakeErasureLedger::plant($scope, SystemClock::now()->modify('-1 day'));
        }

        $this->assertInstanceOf(\Symfony\Component\HttpKernel\KernelInterface::class, self::$kernel);
        $command = new CommandTester((new Application(self::$kernel))->find('documents:erasure:replay-ledger'));

        $this->assertSame(0, $command->execute([]), $command->getDisplay());
        $this->assertStringContainsString('Replayed 3 ledger scope(s)', $command->getDisplay());
        $this->assertSame([['erased', self::MINE], ['erased', self::THEIRS]], $this->connection()->fetchAllNumeric(
            'SELECT d.state, c.organization_id FROM document d JOIN document_custody c ON c.document_id = d.id '
            . "WHERE c.event = 'erased' ORDER BY c.organization_id",
        ));
        $this->assertNull($this->service(ScopedTenantContext::class)->organizationIdIfAny());
    }

    #[Test]
    public function theAlarmsNameTheDocumentsOfEveryOrganization(): void
    {
        $documents = [$this->plantFor(self::MINE), $this->plantFor(self::THEIRS)];
        $this->connection()->executeStatement(
            "UPDATE document SET state = :received, created_at = NOW() - INTERVAL '30 days'",
            ['received' => DocumentState::Received->value],
        );

        foreach ($documents as $document) {
            $this->service(EnvelopeEncryptor::class)->destroyScope(
                EncryptionScopeId::forDocument($document['scope']),
                DestroyReason::Erasure,
            );
        }

        $log = new TestHandler();
        $logger = new Logger('observability', [$log]);
        $sweep = $this->sweep();
        $storage = $this->service(DocumentStorage::class);
        (new ReportDocumentScansHandler($sweep, $logger))(new ReportDocumentScansMessage());
        (new ReportTombstonedDocumentsHandler($sweep, $logger))(new ReportTombstonedDocumentsMessage());
        (new ReportDocumentStorageHandler($sweep, $storage, $logger))(new ReportDocumentStorageMessage());

        $ids = \array_column($documents, 'id');
        \sort($ids);

        foreach (
            [
                'Documents stuck before a scan verdict.',
                'Documents that are not erased have a destroyed key.',
                'Document rows with no stored object.',
            ] as $alarm
        ) {
            $this->assertSame($ids, $this->idsNamedBy($log, $alarm), $alarm);
        }
    }

    /** An id this answers nothing about is an orphan, and the sweep deletes what an orphan left. */
    #[Test]
    public function theStatesThatDecideWhatIsAnOrphanAreThoseOfEveryOrganization(): void
    {
        $mine = $this->plantFor(self::MINE)['id'];
        $theirs = $this->plantFor(self::THEIRS)['id'];
        $absent = Uuid::generate();

        $states = $this->service(DerivativeReleaseBacklog::class)->statesOf([$mine, $theirs, $absent]);

        $this->assertEqualsCanonicalizing([$mine, $theirs], \array_keys($states));
    }

    /**
     * @return array{id: string, scope: string}
     */
    private function plantFor(string $organizationId): array
    {
        $document = $this->plantNamedDocument('plan.pdf', organizationId: $organizationId);

        return ['id' => $document['id'], 'scope' => $document['scope']];
    }

    private function sweep(): Connection
    {
        $sweep = self::getContainer()->get('doctrine.dbal.sweep_connection');
        $this->assertInstanceOf(Connection::class, $sweep);

        return $sweep;
    }

    /**
     * @return list<mixed>
     */
    private function idsNamedBy(TestHandler $log, string $message): array
    {
        foreach ($log->getRecords() as $record) {
            if ($message === $record->message) {
                $ids = $record->context['documentIds'] ?? [];

                return \is_array($ids) ? \array_values($ids) : [];
            }
        }

        return [];
    }
}
