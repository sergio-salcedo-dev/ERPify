<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Documents\Document;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Erpify\Documents\Document\Application\Derivative\MaterialiseDocumentDerivative;
use Erpify\Documents\Document\Application\Preview\DocumentPreview;
use Erpify\Documents\Document\Application\Preview\KeptPages;
use Erpify\Documents\Document\Application\Preview\PreviewDocument;
use Erpify\Documents\Document\Application\Preview\PreviewSession;
use Erpify\Documents\Document\Domain\Exception\DocumentGone;
use Erpify\Documents\Document\Domain\Exception\DocumentNotReadable;
use Erpify\Documents\Document\Domain\Exception\PreviewRendererUnavailable;
use Erpify\Documents\Document\Domain\Preview\PageRenderer;
use Erpify\Documents\Document\Domain\Preview\PreviewRenderLock;
use Erpify\Documents\Document\Domain\Repository\DocumentRepository;
use Erpify\Documents\Document\Domain\Storage\DocumentStorage;
use Erpify\Documents\Document\Infrastructure\Persistence\Doctrine\DbalDocumentOriginGuard;
use Erpify\Documents\Document\Infrastructure\Persistence\Doctrine\DbalPreviewRenderLock;
use Erpify\Shared\Audit\Application\AuditLogger;
use Erpify\Shared\Crypto\Application\StreamEnvelopeEncryptor;
use Erpify\Shared\Crypto\Domain\EncryptionScopeId;
use Erpify\Shared\Crypto\Domain\Exception\StreamTransferFailed;
use Erpify\Shared\Event\Domain\EventBus;
use Erpify\Shared\Images\Application\CanonicalImageFinder;
use Erpify\Shared\Images\Application\DeleteImage;
use Erpify\Shared\Images\Application\MaterialiseDerivative;
use Erpify\Shared\Images\Application\ReleaseDerivatives;
use Erpify\Shared\Images\Domain\Exception\ImageProcessingFailed;
use Erpify\Shared\Images\Domain\Exception\ImageResourceLimitExceeded;
use Erpify\Shared\Images\Domain\ImageId;
use Erpify\Shared\Images\Domain\ImageProcessor;
use Erpify\Shared\Images\Domain\Read\UnservableImage;
use Erpify\Shared\Images\Domain\Repository\ImageRepository;
use Erpify\Shared\Images\Domain\Storage\ImageStorage;
use Erpify\Shared\Persistence\Application\TransactionManager;
use Erpify\Shared\Tenancy\Application\TenantContext;
use Erpify\Tests\Double\Renderer\FakePageRenderer;
use Erpify\Tests\Functional\SeatsAnOrganization;
use Erpify\Tests\Functional\Shared\Images\Fixtures\ImageReleaseRig;
use Erpify\Tests\Support\Database\OwnerConnection;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Psr\Log\NullLogger;
use RuntimeException;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Throwable;

/**
 * What the preview does when something moves under it or fails beside it: a document erased while a view waited, a
 * render bound that is full, a storage read that breaks, a pipeline that cannot process an image, and a kept page
 * whose bytes are gone. The plain matrix is `PreviewDocumentFunctionalTest`.
 *
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects") both modules' collaborators, wired over one database
 * @SuppressWarnings("PHPMD.TooManyPublicMethods") one test per ending
 */
#[CoversClass(PreviewDocument::class)]
#[CoversClass(PreviewSession::class)]
#[CoversClass(KeptPages::class)]
#[CoversClass(DbalPreviewRenderLock::class)]
final class PreviewDocumentResilienceFunctionalTest extends KernelTestCase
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
        ImageReleaseRig::purge($this->outside);
        $this->log = new TestHandler();
    }

    protected function tearDown(): void
    {
        ImageReleaseRig::purge($this->outside);
        $this->outside->close();
        $this->endPreviewCase();
        parent::tearDown();
    }

    /**
     * @param class-string<Throwable> $expected
     */
    #[Test]
    #[DataProvider('provideAViewThatWaitedNeverServesAPageOfADocumentThatLeftReadyCases')]
    public function aViewThatWaitedNeverServesAPageOfADocumentThatLeftReady(
        string $state,
        string $expected,
    ): void {
        $id = $this->fileReadyDocument($this->pdf());
        $materialise = $this->service(MaterialiseDocumentDerivative::class);
        $outside = $this->outside;
        // While this view waits for the lock, the holder keeps the page and then the document leaves `Ready`.
        $lock = new ScriptedPreviewRenderLock(
            $this->service(PreviewRenderLock::class),
            static function () use ($materialise, $outside, $id, $state): void {
                $materialise->materialise($id, FakePageRenderer::pageImage(1), 'image/png', 1);
                $outside->executeStatement(
                    'UPDATE document SET state = :state WHERE id = CAST(:id AS UUID)',
                    ['state' => $state, 'id' => $id],
                );
            },
        );

        $thrown = $this->refusalOf($this->previewer(lock: $lock), $id);

        $this->assertInstanceOf($expected, $thrown);
        $this->assertCount(1, $this->derivativesOf($id), 'the page is there, and is not served');
        $this->assertSame(0, $this->previewRows(), 'a refused view writes no audit row');
    }

    /**
     * @return iterable<string, array{string, class-string<Throwable>}>
     */
    public static function provideAViewThatWaitedNeverServesAPageOfADocumentThatLeftReadyCases(): iterable
    {
        yield 'it is erased' => ['erased', DocumentGone::class];
        yield 'it is quarantined' => ['quarantined', DocumentNotReadable::class];
    }

    #[Test]
    public function aViewOverTheGlobalRenderBoundIsRefusedAtOnceAndLetsTheDocumentGo(): void
    {
        $lock = new DbalPreviewRenderLock($this->application(), 1, 2);
        $document = '0198c5a0-0000-7000-8000-00000000000a';
        $place = static fn (int $index): array => ['name' => 'documents.preview.place:' . $index];
        $this->outside->fetchOne('SELECT pg_advisory_lock(hashtextextended(:name, 0))', $place(0));
        $this->outside->fetchOne('SELECT pg_advisory_lock(hashtextextended(:name, 0))', $place(1));
        $ran = 0;
        $work = static function () use (&$ran): int {
            return ++$ran;
        };

        try {
            $started = \hrtime(true);
            $this->assertInstanceOf(
                PreviewRendererUnavailable::class,
                $this->thrownBy(static fn (): mixed => $lock->whileHolding($document, $work)),
            );
            $this->assertLessThan(500_000_000, \hrtime(true) - $started, 'a place is never waited for');
            $this->assertTrue(
                $this->outside->fetchOne(
                    'SELECT pg_try_advisory_lock(hashtextextended(:name, 0))',
                    ['name' => 'documents.preview.render:' . $document],
                ),
                "the refused view let go of the document's lock",
            );
            $this->outside->fetchOne(
                'SELECT pg_advisory_unlock(hashtextextended(:name, 0))',
                ['name' => 'documents.preview.render:' . $document],
            );

            // One place is given back: the next view takes it.
            $this->outside->fetchOne('SELECT pg_advisory_unlock(hashtextextended(:name, 0))', $place(1));
            $lock->whileHolding($document, $work);
            $this->assertSame(1, $ran);
            $this->assertTrue(
                $this->outside->fetchOne('SELECT pg_try_advisory_lock(hashtextextended(:name, 0))', $place(1)),
                'and gives it back when its work ends',
            );
        } finally {
            $this->outside->executeStatement('SELECT pg_advisory_unlock_all()');
        }
    }

    #[Test]
    public function aTransferThatFailsBeforeTheFirstChunkIsAFaultAndNotADocumentWithNoPreview(): void
    {
        $id = $this->fileReadyDocument($this->pdf());
        $scope = EncryptionScopeId::forDocument('0198c5a0-0000-7000-8000-00000000000b');
        $failure = StreamTransferFailed::forScope($scope);
        $encryptor = new ScriptedUnsealEncryptor('', 1, $failure, 1);

        $thrown = $this->refusalOf($this->previewer(encryptor: $encryptor), $id);

        $this->assertSame($failure, $thrown, 'the transfer failure propagates, as on the read');
        $this->assertSame(0, FakePageRenderer::opened());
        $this->assertSame([], $this->log->getRecords(), 'and is not logged as a document that has no preview');
    }

    #[Test]
    public function aTransferThatFailsPartWayIsAFaultAndTheRenderingIsAbandoned(): void
    {
        $id = $this->fileReadyDocument($this->pdf(50_000));
        // The sealer hands over the first bytes and then fails: the renderer took everything it was given.
        $encryptor = new PartWayFailingEncryptor();

        $thrown = $this->refusalOf($this->previewer(encryptor: $encryptor), $id);

        $this->assertInstanceOf(StreamTransferFailed::class, $thrown);
        $this->assertSame(1, FakePageRenderer::opened());
        $this->assertSame(0, FakePageRenderer::rendered(), 'the page was never asked for');
    }

    #[Test]
    #[DataProvider('provideAPipelineFailureIsAnOutageAndNotAMissingPreviewCases')]
    public function aPipelineFailureIsAnOutageAndNotAMissingPreview(Throwable $failure): void
    {
        $id = $this->fileReadyDocument($this->pdf());
        $processor = new ThrowingImageProcessor($failure);

        $thrown = $this->refusalOf($this->previewer(processor: $processor), $id);

        $this->assertInstanceOf(PreviewRendererUnavailable::class, $thrown);
        $records = $this->log->getRecords();
        $this->assertCount(1, $records);
        $record = \array_first($records);
        $this->assertSame('ERROR', $record->level->getName());
        $this->assertSame(
            ['documentId' => $id, 'page' => 1, 'exceptionClass' => $failure::class],
            $record->context,
        );
        $this->assertSame([], $this->derivativesOf($id));
    }

    /**
     * @return iterable<string, array{Throwable}>
     */
    public static function provideAPipelineFailureIsAnOutageAndNotAMissingPreviewCases(): iterable
    {
        yield 'encoding failed' => [new ImageProcessingFailed(new RuntimeException('encoder down'))];
        yield 'a pipeline limit' => [ImageResourceLimitExceeded::decodedPixelsExceeded()];
    }

    #[Test]
    public function aKeptPageWhoseBytesAreGoneIsReleasedAndRenderedAgainOnceTheReleaseHasRun(): void
    {
        $id = $this->fileReadyDocument($this->pdf());
        $this->previewer()->open($id, 1);
        $kept = $this->derivativesOf($id)[0]['id'] ?? $this->fail('the page was not kept');
        $this->service(ImageStorage::class)->delete(ImageId::fromString($kept));

        $thrown = $this->refusalOf($this->previewer(), $id);

        $this->assertInstanceOf(PreviewRendererUnavailable::class, $thrown, 'the caller is told to come back');
        $this->assertSame(1, ImageReleaseRig::queuedFor($this->outside, $kept), 'and the release was requested');
        $this->assertSame(1, FakePageRenderer::rendered(), 'nothing is rendered over the stranded row');
        $this->assertSame(1, $this->previewRows($id), 'the refused view writes no row');

        // The release runs, as the worker would run it.
        $this->service(DeleteImage::class)->delete(ImageId::fromString($kept));
        $this->previewer()->open($id, 1);

        $this->assertSame(2, FakePageRenderer::rendered(), 'the page is rendered again');
        $healed = $this->derivativesOf($id);
        $this->assertCount(1, $healed);
        $this->assertNotSame($kept, $healed[0]['id']);
    }

    #[Test]
    public function aKeptPageWhoseBytesFailTheirDigestStaysAnIntegrityFailureAndIsNotReleased(): void
    {
        $id = $this->fileReadyDocument($this->pdf());
        $this->previewer()->open($id, 1);
        $kept = $this->derivativesOf($id)[0]['id'] ?? $this->fail('the page was not kept');
        $this->connection()->executeStatement(
            'UPDATE image SET digest = :digest WHERE id = CAST(:id AS UUID)',
            ['digest' => \hash('sha256', 'something else'), 'id' => $kept],
        );
        $this->service(EntityManagerInterface::class)->clear();

        $thrown = $this->refusalOf($this->previewer(), $id);

        $this->assertInstanceOf(UnservableImage::class, $thrown);
        $this->assertSame(0, ImageReleaseRig::queuedFor($this->outside, $kept));
        $this->assertCount(1, $this->derivativesOf($id));
    }

    private function previewer(
        ?PreviewRenderLock $lock = null,
        ?StreamEnvelopeEncryptor $encryptor = null,
        ?ImageProcessor $processor = null,
    ): PreviewDocument {
        $lock ??= $this->service(PreviewRenderLock::class);
        $logger = new Logger('observability', [$this->log]);
        $entityManager = $this->service(EntityManagerInterface::class);
        $bus = (new ImageReleaseRig($entityManager))->eventBus();

        return new PreviewDocument(
            $this->service(DocumentRepository::class),
            $this->service(DocumentStorage::class),
            $encryptor ?? $this->service(StreamEnvelopeEncryptor::class),
            $this->service(PageRenderer::class),
            $lock,
            $processor instanceof ImageProcessor
                ? $this->materialiserWith($processor, $bus)
                : $this->service(MaterialiseDocumentDerivative::class),
            new KeptPages(
                $this->service(CanonicalImageFinder::class),
                new ReleaseDerivatives(
                    $this->service(ImageRepository::class),
                    $this->service(TransactionManager::class),
                    $bus,
                    $this->service(TenantContext::class),
                ),
                $lock,
                $logger,
            ),
            $this->service(AuditLogger::class),
            $this->service(TenantContext::class),
            $logger,
        );
    }

    private function materialiserWith(ImageProcessor $processor, EventBus $bus): MaterialiseDocumentDerivative
    {
        return new MaterialiseDocumentDerivative(
            new MaterialiseDerivative(
                $processor,
                $this->service(ImageStorage::class),
                $this->service(ImageRepository::class),
                $this->service(TransactionManager::class),
                $bus,
                new NullLogger(),
                $this->service(TenantContext::class),
            ),
            new DbalDocumentOriginGuard($this->application(), $this->service(TenantContext::class)),
        );
    }

    private function refusalOf(PreviewDocument $previewer, string $id): ?Throwable
    {
        return $this->thrownBy(static fn (): DocumentPreview => $previewer->open($id, 1));
    }

    private function thrownBy(callable $call): ?Throwable
    {
        try {
            $call();
        } catch (Throwable $throwable) {
            return $throwable;
        }

        return null;
    }
}
