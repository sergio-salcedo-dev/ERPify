<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Shared\Images\Application;

use Erpify\Shared\Images\Application\CanonicalImageBytes;
use Erpify\Shared\Images\Application\CanonicalImageFinder;
use Erpify\Shared\Images\Domain\DerivativeOrigin;
use Erpify\Shared\Images\Domain\Entity\Image;
use Erpify\Shared\Images\Domain\ImageId;
use Erpify\Shared\Images\Domain\Read\ImageNotAvailable;
use Erpify\Shared\Images\Domain\Read\UnservableImage;
use Erpify\Tests\Double\Tenancy\FixedTenantContext;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * What the read path ANSWERS when the substrate behaves: the bytes and their attributes when both stores
 * hold the image, and the one 404 that covers both ways of not having it.
 *
 * The arm worth naming is the second: an identifier this deployment never stored must not reach storage at
 * all, which is why its double raises if it is asked. That ordering is what keeps an unknown identifier
 * from being a log producer — the measured correction behind this module's log-volume decision.
 *
 * How a MISBEHAVING substrate is translated is a different question with a different set of doubles, and
 * lives in {@see CanonicalImageFinderFailureTranslationTest}.
 *
 * @internal
 */
#[CoversClass(CanonicalImageFinder::class)]
#[CoversClass(CanonicalImageBytes::class)]
#[CoversClass(ImageNotAvailable::class)]
#[CoversClass(UnservableImage::class)]
final class CanonicalImageFinderTest extends TestCase
{
    public function testItReturnsTheStoredBytesWithTheMediaTypeAndDigestOfTheRow(): void
    {
        $storage = new InMemoryImageStorage();
        $repository = new InMemoryImageRepository();
        $image = ImageFinderHarness::storedImage($storage, $repository);

        $found = ImageFinderHarness::finder($repository, $storage)->find($image->id());

        $this->assertSame(ImageFinderHarness::BYTES, $found->bytes);
        $this->assertSame('image/webp', $found->mediaType);
        $this->assertSame(\hash('sha256', ImageFinderHarness::BYTES), $found->digest);
    }

    public function testAnAbsentRowIsNotAvailableAndStorageIsNeverAsked(): void
    {
        // The order matters beyond tidiness: an identifier this deployment never stored must not reach
        // storage at all, which is what keeps an unknown id from being a log producer.
        $storage = new PermanentlyFailingImageStorage();

        $this->expectException(ImageNotAvailable::class);

        ImageFinderHarness::finder(new InMemoryImageRepository(), $storage)->find(ImageId::generate());
    }

    public function testADependentImageIsNotServedByThisRouteAndStorageIsNeverAsked(): void
    {
        // A derivative of evidence is its origin's data: the route every member may call answers as for an absent
        // image, before a byte is read, whether or not its bytes are there.
        $repository = new InMemoryImageRepository();
        $dependent = new Image(
            ImageId::generate(),
            FixedTenantContext::ORGANIZATION_ID,
            \hash('sha256', ImageFinderHarness::BYTES),
            'image/webp',
            10,
            10,
            \strlen(ImageFinderHarness::BYTES),
            new DerivativeOrigin('Documents.Document', '0190e9c2-7b5a-7d40-9c8f-2f9b5d3e1e01'),
        );
        $repository->save($dependent);

        $this->expectException(ImageNotAvailable::class);

        ImageFinderHarness::finder($repository, new PermanentlyFailingImageStorage())->find($dependent->id());
    }

    public function testADerivativeIsFoundByThePartOfTheOriginItRendersAndOnlyByThat(): void
    {
        $storage = new InMemoryImageStorage();
        $repository = new InMemoryImageRepository();
        $origin = new DerivativeOrigin('Documents.Document', '0190e9c2-7b5a-7d40-9c8f-2f9b5d3e1e01');
        $page = new Image(
            ImageId::generate(),
            FixedTenantContext::ORGANIZATION_ID,
            \hash('sha256', ImageFinderHarness::BYTES),
            'image/webp',
            10,
            10,
            \strlen(ImageFinderHarness::BYTES),
            $origin,
            2,
        );
        $repository->save($page);
        $storage->store($page->id(), ImageFinderHarness::BYTES);
        $finder = ImageFinderHarness::finder($repository, $storage);

        $found = $finder->findDerivative($origin, 2);

        $this->assertInstanceOf(CanonicalImageBytes::class, $found);
        $this->assertSame(ImageFinderHarness::BYTES, $found->bytes);
        $this->assertSame('image/webp', $found->mediaType);
        $this->assertNull($finder->findDerivative($origin, 1), 'another part of the same origin');
        $other = new DerivativeOrigin('Documents.Document', '0190e9c2-7b5a-7d40-9c8f-2f9b5d3e1e02');
        $this->assertNull($finder->findDerivative($other, 2), 'the same part of another origin');
    }

    public function testADerivativeWhoseBytesFailTheirDigestIsNotServed(): void
    {
        $storage = new InMemoryImageStorage();
        $repository = new InMemoryImageRepository();
        $origin = new DerivativeOrigin('Documents.Document', '0190e9c2-7b5a-7d40-9c8f-2f9b5d3e1e01');
        $page = new Image(
            ImageId::generate(),
            FixedTenantContext::ORGANIZATION_ID,
            \hash('sha256', 'what was kept'),
            'image/webp',
            10,
            10,
            13,
            $origin,
            1,
        );
        $repository->save($page);
        $storage->store($page->id(), 'something else');

        $this->expectException(UnservableImage::class);

        ImageFinderHarness::finder($repository, $storage)->findDerivative($origin, 1);
    }

    public function testAConfirmedByteAbsenceIsTheSameAnswerAsAnAbsentRow(): void
    {
        $storage = new InMemoryImageStorage();
        $repository = new InMemoryImageRepository();
        $image = ImageFinderHarness::storedImage($storage, $repository);
        $storage->objects = [];

        $this->expectException(ImageNotAvailable::class);

        ImageFinderHarness::finder($repository, $storage)->find($image->id());
    }
}
