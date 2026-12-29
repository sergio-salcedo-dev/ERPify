<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Documents\Document;

use Doctrine\DBAL\Connection;
use Erpify\Documents\Document\Application\Derivative\DocumentDerivativeOrigin;
use Erpify\Documents\Document\Application\Derivative\MaterialiseDocumentDerivative;
use Erpify\Documents\Document\Application\Preview\DocumentPreview;
use Erpify\Documents\Document\Application\Preview\KeptPages;
use Erpify\Documents\Document\Application\Preview\PreviewDocument;
use Erpify\Documents\Document\Application\Preview\PreviewSession;
use Erpify\Documents\Document\Domain\Entity\Document;
use Erpify\Documents\Document\Domain\Exception\DocumentGone;
use Erpify\Documents\Document\Domain\Exception\DocumentIntegrityFailure;
use Erpify\Documents\Document\Domain\Exception\DocumentNotReadable;
use Erpify\Documents\Document\Domain\Exception\InvalidPreviewPage;
use Erpify\Documents\Document\Domain\Exception\PreviewRendererUnavailable;
use Erpify\Documents\Document\Domain\Exception\PreviewUnavailable;
use Erpify\Documents\Document\Domain\Preview\PageRenderer;
use Erpify\Documents\Document\Domain\Preview\PreviewRenderLock;
use Erpify\Documents\Document\Domain\Repository\DocumentRepository;
use Erpify\Documents\Document\Domain\Storage\DocumentStorage;
use Erpify\Documents\Document\Domain\Storage\StorageArea;
use Erpify\Documents\Document\Infrastructure\Persistence\Doctrine\DbalPreviewRenderLock;
use Erpify\Shared\Audit\Application\AuditLogger;
use Erpify\Shared\Crypto\Application\Keystore;
use Erpify\Shared\Crypto\Application\StreamEnvelopeEncryptor;
use Erpify\Shared\Crypto\Domain\DestroyReason;
use Erpify\Shared\Crypto\Domain\EncryptionScopeId;
use Erpify\Shared\Images\Application\CanonicalImageFinder;
use Erpify\Shared\Persistence\Application\TransactionManager;
use Erpify\Shared\Tenancy\Application\TenantContext;
use Erpify\Tests\Double\Renderer\FakePageRenderer;
use Erpify\Tests\Double\Tenancy\FixedTenantContext;
use Erpify\Tests\Functional\SeatsAnOrganization;
use Erpify\Tests\Support\Database\OwnerConnection;
use LogicException;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestDox;
use RuntimeException;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The preview's use case against real Postgres, the real document volume, the real sealer and the real images
 * pipeline, with the scripted renderer: what it does at each crypto outcome, who wins each race, and what it leaves
 * behind when it refuses. `PreviewDocument` is a registered reader in `CryptoReadBoundaryGateTest`, and what it does
 * at each of the two crypto causes is what the error contract's line for it states: `dek-destroyed` answers `gone`
 * (an alarm unless the re-read row is `Erased`) and `decryption-failed` answers the marker-less
 * `document-integrity-failure`, and neither sends the renderer anything it will render.
 *
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 * @SuppressWarnings("PHPMD.TooManyPublicMethods") one test per ending
 * @SuppressWarnings("PHPMD.TooManyMethods") the same
 * @SuppressWarnings("PHPMD.ExcessiveClassLength") the same
 */
#[CoversClass(PreviewDocument::class)]
#[CoversClass(PreviewSession::class)]
#[CoversClass(DocumentPreview::class)]
#[CoversClass(DbalPreviewRenderLock::class)]
final class PreviewDocumentFunctionalTest extends KernelTestCase
{
    use PlantsPreviewableDocuments;
    use SeatsAnOrganization;

    private TestHandler $log;

    private Connection $outside;

    #[Override]
    protected function setUp(): void
    {
        self::bootKernel();
        $this->enterOrganization();
        $this->beginPreviewCase();
        $this->outside = OwnerConnection::openBeside($this->connection());
        $this->log = new TestHandler();
    }

    protected function tearDown(): void
    {
        $this->outside->close();
        $this->endPreviewCase();
        parent::tearDown();
    }

    #[Test]
    public function aFirstViewSendsTheWholeOriginalOnceAndKeepsTheRenderedPage(): void
    {
        $original = $this->pdf(200_000);
        $id = $this->fileReadyDocument($original);

        $preview = $this->previewer()->open($id, 1);

        $this->assertSame(\strlen($original), FakePageRenderer::bytesSeen(), 'every byte, once');
        $this->assertSame(1, FakePageRenderer::rendered());
        $this->assertIsArray(\getimagesizefromstring($preview->bytes));
        $this->assertStringStartsWith('image/', $preview->mediaType);
        $this->assertSame([1], \array_column($this->derivativesOf($id), 'part'));
        $this->assertSame(1, $this->previewRows($id));
        $this->assertSame([], $this->log->getRecords());
    }

    #[Test]
    public function aPageOutsideThePreviewedRangeIsRefusedBeforeAnyLookup(): void
    {
        foreach ([0, 11, -1] as $page) {
            try {
                $this->previewer()->open('not-even-an-id', $page);
                $this->fail('A page outside the range must be refused.');
            } catch (InvalidPreviewPage) {
                $this->assertSame(0, FakePageRenderer::opened());
            }
        }
    }

    #[Test]
    #[TestDox('A destroyed key (dek-destroyed) under a live row answers gone with an alarm, and nothing is rendered')]
    public function aDestroyedKeyUnderALiveRowAnswersGoneWithAnAlarm(): void
    {
        $id = $this->fileReadyDocument($this->pdf());
        $this->destroyTheKeyOf($id);

        try {
            $this->previewer()->open($id, 1);
            $this->fail('A document whose key is destroyed must not be previewed.');
        } catch (DocumentGone) {
            $this->assertSame(['documentId' => $id, 'reason' => 'key-destroyed'], $this->alarmContext());
            $this->assertSame(0, FakePageRenderer::rendered());
            $this->assertNothingWasKept($id);
        }
    }

    #[Test]
    #[TestDox('An erasure between the snapshot and the open (dek-destroyed) answers gone with no alarm')]
    public function anErasureBetweenTheSnapshotAndTheOpenAnswersGoneWithNoAlarm(): void
    {
        $id = $this->fileReadyDocument($this->pdf());
        $scope = $this->scopeOf($id);
        $storage = $this->service(DocumentStorage::class);
        $outside = $this->outside;
        $racing = new DocumentStorageThatRunsBeforeOpen($storage, static function () use (
            $outside,
            $id,
            $storage,
            $scope,
        ): void {
            $outside->executeStatement(
                "UPDATE document SET state = 'erased' WHERE id = CAST(:id AS UUID)",
                ['id' => $id],
            );
            $storage->delete(StorageArea::Final, $scope);
        });

        try {
            $this->previewer(storage: $racing)->open($id, 1);
            $this->fail('A document erased mid-view must not be previewed.');
        } catch (DocumentGone) {
            $this->assertSame([], $this->log->getRecords(), 'an erasure is an expected outcome, never an alarm');
            $this->assertNothingWasKept($id);
        }
    }

    #[Test]
    #[TestDox('An altered object (decryption-failed) answers the integrity failure, and nothing is rendered')]
    public function anAlteredObjectAnswersTheIntegrityFailure(): void
    {
        $id = $this->fileReadyDocument($this->pdf(100_000));
        $this->flipAByteOfTheFinalObject($id);

        $this->assertIntegrityFailure($id, 'authentication-failed');
    }

    #[Test]
    public function aMissingObjectAnswersTheIntegrityFailure(): void
    {
        $id = $this->fileReadyDocument($this->pdf());
        $this->service(DocumentStorage::class)->delete(StorageArea::Final, $this->scopeOf($id));

        $this->assertIntegrityFailure($id, 'object-missing');
    }

    #[Test]
    public function aDigestThatDoesNotMatchTheRowIsRefusedAfterTheBytesWereSentAndBeforeTheyAreRendered(): void
    {
        $original = $this->pdf();
        $id = $this->fileReadyDocument($original);
        $this->connection()->executeStatement(
            'UPDATE document SET digest = :digest WHERE id = CAST(:id AS UUID)',
            ['digest' => \hash('sha256', 'something else'), 'id' => $id],
        );

        $this->assertIntegrityFailure($id, 'digest-mismatch');
        $this->assertSame(\strlen($original), FakePageRenderer::bytesSeen(), 'the bytes were streamed');
    }

    #[Test]
    public function anOriginalLongerThanTheRowSaysStopsAtTheFirstChunkPastItsSize(): void
    {
        $id = $this->fileReadyDocument($this->pdf(300_000));
        $this->connection()->executeStatement(
            'UPDATE document SET size_bytes = 1000 WHERE id = CAST(:id AS UUID)',
            ['id' => $id],
        );

        $this->assertIntegrityFailure($id, 'size-mismatch');
        $this->assertLessThan(100_000, FakePageRenderer::bytesSeen(), 'not sent to its end');
    }

    #[Test]
    public function anOriginalShorterThanTheRowSaysIsRefused(): void
    {
        $id = $this->fileReadyDocument($this->pdf());
        $this->connection()->executeStatement(
            'UPDATE document SET size_bytes = size_bytes + 1 WHERE id = CAST(:id AS UUID)',
            ['id' => $id],
        );

        $this->assertIntegrityFailure($id, 'size-mismatch');
    }

    #[Test]
    public function aDocumentWithNoPreviewIsLoggedWithItsReasonAsANoticeAndNotAsAnAlarm(): void
    {
        $id = $this->fileReadyDocument('plain text, not a PDF');

        try {
            $this->previewer()->open($id, 1);
            $this->fail('A document that is not a PDF has no preview.');
        } catch (PreviewUnavailable $unavailable) {
            $this->assertSame(PreviewUnavailable::REASON_NOT_A_PDF, $unavailable->reason());
            $records = $this->log->getRecords();
            $this->assertCount(1, $records);
            $record = \array_first($records);
            $this->assertSame('NOTICE', $record->level->getName());
            $this->assertSame(['documentId' => $id, 'page' => 1, 'reason' => 'not-a-pdf'], $record->context);
            $this->assertSame(0, FakePageRenderer::opened(), 'no byte left the process');
        }
    }

    #[Test]
    public function twoFirstViewsOfOnePageKeepOneDerivativeAndTheLoserServesTheWinnersPage(): void
    {
        $id = $this->fileReadyDocument($this->pdf());
        $objects = \count($this->storedImageObjects());
        $materialise = $this->service(MaterialiseDocumentDerivative::class);
        // While this view's render is in flight, another keeps page 1 first: a different image, so the bytes
        // answered say whose page was served.
        $winner = FakePageRenderer::pageImage(7);
        FakePageRenderer::beforeAnswering(static function () use ($materialise, $id, $winner): void {
            $materialise->materialise($id, $winner, 'image/png', 1);
        });

        $preview = $this->previewer(lock: new ScriptedPreviewRenderLock())->open($id, 1);

        $this->assertCount(1, $this->derivativesOf($id), 'the unique constraint kept one');
        $this->assertSame(
            $this->service(CanonicalImageFinder::class)
                ->findDerivative(DocumentDerivativeOrigin::of($id), 1)
                ?->bytes,
            $preview->bytes,
        );
        $this->assertCount($objects + 1, $this->storedImageObjects(), "the loser's bytes were discarded");
        $this->assertSame(1, $this->previewRows($id));
    }

    #[Test]
    public function aViewThatWaitedForAnotherRenderFindsThePageKeptAndRendersNothing(): void
    {
        $id = $this->fileReadyDocument($this->pdf());
        $inner = $this->service(PreviewRenderLock::class);
        $materialise = $this->service(MaterialiseDocumentDerivative::class);
        // The holder this view waited for kept the page just before it let go.
        $lock = new ScriptedPreviewRenderLock($inner, static function () use ($materialise, $id): void {
            $materialise->materialise($id, FakePageRenderer::pageImage(1), 'image/png', 1);
        });

        $this->previewer(lock: $lock)->open($id, 1);

        $this->assertSame(0, FakePageRenderer::opened(), 'the original was not unsealed a second time');
        $this->assertCount(1, $this->derivativesOf($id));
    }

    #[Test]
    public function anErasureThatCommitsWhileThePageIsRenderedAnswersGoneAndKeepsNothing(): void
    {
        $id = $this->fileReadyDocument($this->pdf());
        $outside = $this->outside;
        FakePageRenderer::beforeAnswering(static function () use ($outside, $id): void {
            $outside->executeStatement(
                "UPDATE document SET state = 'erased' WHERE id = CAST(:id AS UUID)",
                ['id' => $id],
            );
        });

        try {
            $this->previewer()->open($id, 1);
            $this->fail('A page rendered across an erasure must not be kept or served.');
        } catch (DocumentGone) {
            $this->assertNothingWasKept($id);
        }
    }

    #[Test]
    public function aDocumentThatLeftReadyWhileThePageWasRenderedIsNotReadableAndKeepsNothing(): void
    {
        $id = $this->fileReadyDocument($this->pdf());
        $outside = $this->outside;
        FakePageRenderer::beforeAnswering(static function () use ($outside, $id): void {
            $outside->executeStatement(
                "UPDATE document SET state = 'quarantined' WHERE id = CAST(:id AS UUID)",
                ['id' => $id],
            );
        });

        try {
            $this->previewer()->open($id, 1);
            $this->fail('A page of a document that is no longer Ready must not be kept or served.');
        } catch (DocumentNotReadable) {
            $this->assertNothingWasKept($id);
        }
    }

    #[Test]
    public function aFailedAuditWriteRefusesTheViewAndHandsBackNoByte(): void
    {
        $id = $this->fileReadyDocument($this->pdf());

        try {
            $this->previewer(audit: new ThrowingAuditLogger(new RuntimeException('audit store down')))->open($id, 1);
            $this->fail('A view that cannot be audited must not be served.');
        } catch (RuntimeException $failure) {
            $this->assertSame('audit store down', $failure->getMessage());
            $this->assertSame(0, $this->previewRows());
        }
    }

    #[Test]
    public function theRenderLockExcludesASecondSessionForTheSameDocumentOnly(): void
    {
        $lock = new DbalPreviewRenderLock($this->application(), 1);
        $outside = $this->outside;
        $held = '0198c5a0-0000-7000-8000-000000000001';
        $other = '0198c5a0-0000-7000-8000-000000000002';
        $name = static fn (string $id): array => ['name' => 'documents.preview.render:' . $id];
        $ran = [];
        $work = static function (string $id) use (&$ran): callable {
            return static function () use ($id, &$ran): int {
                $ran[] = $id;

                return \count($ran);
            };
        };
        $outside->fetchOne('SELECT pg_advisory_lock(hashtextextended(:name, 0))', $name($held));

        try {
            $this->assertSame(1, $lock->whileHolding($other, $work($other)), "the work's own answer comes back");

            try {
                $lock->whileHolding(\strtoupper($held), $work($held));
                $this->fail('A held document must not be rendered by a second session.');
            } catch (PreviewRendererUnavailable) {
                // The wait ran out, whatever the spelling of the id: the caller is told to come back.
            }
        } finally {
            $outside->fetchOne('SELECT pg_advisory_unlock(hashtextextended(:name, 0))', $name($held));
        }

        $lock->whileHolding($held, $work($held));

        $this->assertSame([$other, $held], $ran, 'the held document ran only once its holder let go');
        $this->assertTrue(
            $outside->fetchOne('SELECT pg_try_advisory_lock(hashtextextended(:name, 0))', $name($held)),
            'and the lock was let go when the work ended',
        );
    }

    #[Test]
    public function theRenderLockIsLetGoWhenTheWorkThrows(): void
    {
        $lock = new DbalPreviewRenderLock($this->application(), 1);
        $id = '0198c5a0-0000-7000-8000-000000000003';

        try {
            $lock->whileHolding($id, $this->workThatFails());
            $this->fail("The work's failure must reach the caller.");
        } catch (RuntimeException $failure) {
            $this->assertSame('the render failed', $failure->getMessage());
        }

        $this->assertTrue($this->outside->fetchOne(
            'SELECT pg_try_advisory_lock(hashtextextended(:name, 0))',
            ['name' => 'documents.preview.render:' . $id],
        ));
    }

    #[Test]
    public function theRenderLockRefusesToBeTakenInsideATransaction(): void
    {
        $lock = new DbalPreviewRenderLock($this->application(), 1);

        $this->expectException(LogicException::class);

        $this->service(TransactionManager::class)->transactional(
            static fn (): mixed => $lock->whileHolding(
                '0198c5a0-0000-7000-8000-000000000004',
                static fn (): null => null,
            ),
        );
    }

    /**
     * @return callable(): int
     */
    private function workThatFails(): callable
    {
        return static fn (): int => throw new RuntimeException('the render failed');
    }

    private function assertIntegrityFailure(string $id, string $reason): void
    {
        try {
            $this->previewer()->open($id, 1);
            $this->fail('A document that cannot be verified must not be previewed.');
        } catch (DocumentIntegrityFailure) {
            $this->assertSame(['documentId' => $id, 'reason' => $reason], $this->alarmContext());
            $this->assertSame(0, FakePageRenderer::rendered(), 'the renderer was never asked for the page');
            $this->assertNothingWasKept($id);
        }
    }

    private function assertNothingWasKept(string $id): void
    {
        $this->assertSame([], $this->derivativesOf($id));
        $this->assertSame(0, $this->previewRows(), 'a refused view writes no audit row');
    }

    private function previewer(
        ?AuditLogger $audit = null,
        ?DocumentStorage $storage = null,
        ?PreviewRenderLock $lock = null,
    ): PreviewDocument {
        return new PreviewDocument(
            $this->service(DocumentRepository::class),
            $storage ?? $this->service(DocumentStorage::class),
            $this->service(StreamEnvelopeEncryptor::class),
            $this->service(PageRenderer::class),
            $lock ?? $this->service(PreviewRenderLock::class),
            $this->service(MaterialiseDocumentDerivative::class),
            $this->service(KeptPages::class),
            $audit ?? $this->service(AuditLogger::class),
            $this->service(TenantContext::class),
            new Logger('observability', [$this->log]),
        );
    }

    private function scopeOf(string $id): string
    {
        $document = $this->service(DocumentRepository::class)->findById(FixedTenantContext::ORGANIZATION_ID, $id);
        $this->assertInstanceOf(Document::class, $document);

        return $document->scopeId();
    }

    private function destroyTheKeyOf(string $id): void
    {
        $scope = $this->scopeOf($id);
        $this->service(TransactionManager::class)->transactional(
            fn () => $this->service(Keystore::class)->destroy(
                EncryptionScopeId::forDocument($scope),
                DestroyReason::Erasure,
            ),
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function alarmContext(): array
    {
        $records = $this->log->getRecords();
        $this->assertCount(1, $records, 'exactly one alarm line');
        $record = \array_first($records);
        $this->assertSame('ERROR', $record->level->getName());

        /** @var array<string, mixed> $context */
        $context = $record->context;

        return $context;
    }
}
