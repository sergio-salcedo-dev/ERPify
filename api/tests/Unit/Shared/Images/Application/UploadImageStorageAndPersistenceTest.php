<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Shared\Images\Application;

use Erpify\Shared\Images\Application\UploadImage;
use Erpify\Shared\Images\Domain\CanonicalImage;
use Erpify\Shared\Images\Domain\Entity\Image;
use Erpify\Shared\Images\Domain\Repository\ImageRepository;
use Erpify\Shared\Persistence\Application\TransactionManager;
use Erpify\Tests\Double\Tenancy\FixedTenantContext;
use Erpify\Tests\Unit\Shared\Persistence\Double\ImmediateTransactionManager;
use InvalidArgumentException;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The steps this use case gained beyond assembling the aggregate: what reaches storage, in what order, and
 * what is deliberately left behind when something fails.
 *
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects") the subject is the collaboration itself, so the doubles
 *                                                   for every port it drives are the test
 */
#[CoversClass(UploadImage::class)]
final class UploadImageStorageAndPersistenceTest extends TestCase
{
    public function testOnlyTheCanonicalBytesEverReachStorage(): void
    {
        $storage = new InMemoryImageStorage();
        $canonical = new CanonicalImage('canonical-bytes', 'image/webp', 10, 20);

        $image = $this->uploadImage($storage, processor: new StubImageProcessor($canonical))
            ->upload(FixedTenantContext::ORGANIZATION_ID, 'ORIGINAL-UPLOADED-BYTES')
        ;

        $this->assertSame(['canonical-bytes'], \array_values($storage->objects));
        $this->assertSame('canonical-bytes', $storage->read($image->id()));
    }

    /**
     * The aggregate validates in its constructor, so building it after the write would let a degenerate
     * canonical representation strand an object through a VALIDATION path — a failure that has nothing to
     * do with infrastructure, and one this use case does not compensate for either.
     */
    public function testAValidationFailureLeavesNothingBehindInStorage(): void
    {
        $storage = new InMemoryImageStorage();
        // Zero-length canonical bytes: `CanonicalImage` derives `byteSize` from them and does not validate,
        // while the aggregate refuses a non-positive size.
        $degenerate = new CanonicalImage('', 'image/png', 10, 20);

        $this->expectException(InvalidArgumentException::class);

        try {
            $service = $this->uploadImage($storage, processor: new StubImageProcessor($degenerate));
            $service->upload(FixedTenantContext::ORGANIZATION_ID, 'raw');
        } finally {
            $this->assertSame([], $storage->objects, 'nothing may be written before the aggregate is valid');
        }
    }

    /**
     * The accepted residue, asserted rather than assumed: a write that succeeded is not coupled to the row,
     * so a failure afterwards leaves the object with no row referencing it — and nothing here reverses or
     * collects it. That is a decision about scope, and this test is what makes it visible if it changes.
     */
    public function testAPersistenceFailureLeavesTheStoredObjectOrphanedAndUncompensated(): void
    {
        $storage = new InMemoryImageStorage();
        $canonical = new CanonicalImage('canonical-bytes', 'image/png', 4, 4);

        // `expectException` rather than a `fail()` inside a `try`: PHPUnit's own assertion failure is a
        // `RuntimeException`, so a catch broad enough to hold the double's failure also swallows the
        // `fail()` that was supposed to red the test.
        $this->expectException(StubPersistenceFailure::class);

        try {
            $this->uploadImage($storage, new StubImageProcessor($canonical), new FailingImageRepository())
                ->upload(FixedTenantContext::ORGANIZATION_ID, 'raw')
            ;
        } finally {
            $this->assertCount(1, $storage->objects, 'the orphan is accepted, not silently cleaned up');
        }
    }

    /**
     * Two properties in one sequence: the bytes are written BEFORE the transaction opens — so no rollback
     * is ever expected to undo a filesystem write — and the caller receives the aggregate only after the
     * row has committed.
     *
     * @SuppressWarnings("PHPMD.UnusedFormalParameter") `$inner` is a promoted property of the anonymous
     *                                                   probe below and is read in its `transactional()`;
     *                                                   the analyser reports it here, on the enclosing
     *                                                   method, so the suppression has to sit here too —
     *                                                   which means it blankets that whole class
     */
    public function testTheObjectIsStoredBeforeTheTransactionAndReturnedOnlyAfterItCommits(): void
    {
        $storage = new InMemoryImageStorage();
        $transactions = new ImmediateTransactionManager();
        $canonical = new CanonicalImage('canonical-bytes', 'image/png', 4, 4);
        $repository = new InMemoryImageRepository();

        $probe = new class ($storage, $transactions) implements TransactionManager {
            public bool $storedBeforeTheTransaction = false;

            /**
             * @SuppressWarnings("PHPMD.UnusedFormalParameter") both promoted properties are read below;
             *                                                   promotion inside an anonymous class is
             *                                                   invisible to the analyser
             */
            public function __construct(
                private readonly InMemoryImageStorage $storage,
                private readonly ImmediateTransactionManager $inner,
            ) {
            }

            #[Override]
            public function transactional(callable $operation): mixed
            {
                $this->storedBeforeTheTransaction = [] !== $this->storage->objects;

                return $this->inner->transactional($operation);
            }
        };

        $service = new UploadImage(new StubImageProcessor($canonical), $storage, $repository, $probe);
        $image = $service->upload(FixedTenantContext::ORGANIZATION_ID, 'raw');

        $this->assertTrue($probe->storedBeforeTheTransaction);
        $this->assertSame(1, $transactions->committed, 'the row committed');
        $this->assertInstanceOf(
            Image::class,
            $repository->find(FixedTenantContext::ORGANIZATION_ID, $image->id()),
            'and the identity handed back resolves to it',
        );
    }

    private function uploadImage(
        InMemoryImageStorage $storage,
        StubImageProcessor $processor,
        ?ImageRepository $repository = null,
    ): UploadImage {
        return new UploadImage(
            $processor,
            $storage,
            $repository ?? new InMemoryImageRepository(),
            new ImmediateTransactionManager(),
        );
    }
}
