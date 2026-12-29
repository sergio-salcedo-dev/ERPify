<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Shared\Images;

use Doctrine\ORM\EntityManagerInterface;
use Erpify\Shared\Images\Application\DeleteImage;
use Erpify\Shared\Images\Domain\Entity\Image;
use Erpify\Shared\Images\Domain\Exception\ImageOfAnotherOrganization;
use Erpify\Shared\Images\Domain\ImageId;
use Erpify\Shared\Images\Domain\Repository\ImageRepository;
use Erpify\Shared\Images\Domain\Repository\ImagesOfEveryOrganization;
use Erpify\Shared\Images\Domain\Storage\ImageStorage;
use Erpify\Shared\Images\Domain\Storage\ImageStorageException;
use Erpify\Shared\Images\Infrastructure\FlysystemImageStorage;
use Erpify\Shared\Tenancy\Application\TenantContext;
use Erpify\Shared\Tenancy\Infrastructure\ScopedTenantContext;
use Erpify\Tests\Double\Tenancy\FixedTenantContext;
use Erpify\Tests\Functional\SeatsAnOrganization;
use Erpify\Tests\Support\Database\OwnerConnection;
use Erpify\Tests\Unit\Shared\Images\Infrastructure\LocalImageStorages;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The deletion protocol over BOTH real substrates at once — a temporary filesystem and Postgres — because
 * the property it delivers is precisely that the two halves are not atomic and the order between them is
 * the only guarantee available.
 *
 * The unit test beside it pins the same states against doubles, which is what makes each state readable;
 * what it cannot show is that a real repository answers `null` for an absent row and raises for a failed
 * lookup, or that a real filesystem's idempotent absence is the one the use case leans on. Delivery is
 * at-least-once, so "the same message twice" is not an edge case here — it is the ordinary Monday.
 *
 * The rows are committed, because the deletion asks and removes on another connection, and every case takes back what
 * it planted.
 *
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects") both substrates and whoever asks for the deletion
 */
#[CoversClass(DeleteImage::class)]
final class DeleteImageIntegrationTest extends KernelTestCase
{
    use SeatsAnOrganization;

    private string $root;

    /** @var list<string> */
    private array $seeded = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->root = \sys_get_temp_dir() . '/erpify-delete-image-' . \bin2hex(\random_bytes(6));
        \mkdir($this->root, 0o755, true);
    }

    protected function tearDown(): void
    {
        \exec('rm -rf ' . \escapeshellarg($this->root));

        parent::tearDown();
    }

    public function testBothHalvesArePresentAndBothAreGone(): void
    {
        $this->withDeletion(function (
            DeleteImage $deleteImage,
            ImageStorage $storage,
            EntityManagerInterface $entityManager,
        ): void {
            $identifier = $this->seed($storage, $entityManager);

            $deleteImage->delete($identifier);
            $entityManager->clear();

            $this->assertObjectIsGone($storage, $identifier);
            $this->assertFalse($this->rowFor($entityManager, $identifier));
        });
    }

    /**
     * The state the accepted orphans of the upload path make inevitable: a stored object whose row never
     * committed. The request must still release the bytes.
     */
    public function testAnObjectWithNoRowIsStillReleased(): void
    {
        $this->withDeletion(function (
            DeleteImage $deleteImage,
            ImageStorage $storage,
            EntityManagerInterface $entityManager,
        ): void {
            $identifier = ImageId::generate();
            $storage->store($identifier, 'orphaned canonical bytes');
            $this->assertSame(
                'orphaned canonical bytes',
                $storage->read($identifier),
                'seed the object before asserting it is gone',
            );
            $this->assertFalse(
                $this->rowFor($entityManager, $identifier),
                'and there is genuinely no row',
            );

            $deleteImage->delete($identifier);

            $this->assertObjectIsGone($storage, $identifier);
        });
    }

    /**
     * The state the bytes-first order is CHOSEN to produce, over both real substrates.
     *
     * A crash between the two steps leaves the row alive and the object gone, and the argument for this
     * order is that the next delivery resolves it while the mirror image — an object no row can name —
     * is unrecoverable by construction. That argument is the reason the protocol looks the way it does,
     * and until now nothing drove the state it turns on: the storage-failure case below raises inside the
     * root guard, before a byte is touched, so it observes the ORDER of the two lines rather than the
     * retryability of what sits between them.
     */
    public function testARowWhoseObjectIsAlreadyGoneIsClosedByTheNextDelivery(): void
    {
        $this->withDeletion(function (
            DeleteImage $deleteImage,
            ImageStorage $storage,
            EntityManagerInterface $entityManager,
        ): void {
            $identifier = $this->seed($storage, $entityManager);

            // The crash, reproduced: the bytes are released and the process dies before the row is.
            $storage->delete($identifier);
            $this->assertObjectIsGone($storage, $identifier);
            $this->assertTrue(
                $this->rowFor($entityManager, $identifier),
                'the intermediate state is a live row over absent bytes, or this case proves nothing',
            );

            $deleteImage->delete($identifier);
            $entityManager->clear();

            $this->assertObjectIsGone($storage, $identifier);
            $this->assertFalse(
                $this->rowFor($entityManager, $identifier),
                'the redelivery must close the pair rather than stalling on the absent object',
            );
        });
    }

    /**
     * At-least-once delivery, made concrete: the second run must not fail, must not resurrect the row and
     * must leave the same final state. It is the case an implementation that treated absence as an error
     * would pass every other test and fail here, in production, on a redelivery.
     */
    public function testASecondDeliveryOfTheSameRequestLeavesTheSameStateAndDoesNotFail(): void
    {
        $this->withDeletion(function (
            DeleteImage $deleteImage,
            ImageStorage $storage,
            EntityManagerInterface $entityManager,
        ): void {
            $identifier = $this->seed($storage, $entityManager);

            $deleteImage->delete($identifier);
            $entityManager->clear();
            $deleteImage->delete($identifier);
            $entityManager->clear();

            $this->assertObjectIsGone($storage, $identifier);
            $this->assertFalse(
                $this->rowFor($entityManager, $identifier),
                'the row must not come back',
            );
        });
    }

    /**
     * Bytes first is only worth anything if the failure in between leaves a retryable state. With the
     * substrate unreachable the row must survive: a request that dropped the row while the bytes stayed
     * would strand them behind a reference this module keeps no record of.
     */
    public function testAStorageFailureLeavesTheRowIntactSoTheRequestStaysRetryable(): void
    {
        $this->withDeletion(function (
            DeleteImage $deleteImage,
            ImageStorage $storage,
            EntityManagerInterface $entityManager,
        ): void {
            $identifier = $this->seed($storage, $entityManager);
            $unreachable = $this->storageRootedAt($this->root . '/never-provisioned');

            $failing = new DeleteImage(
                $unreachable,
                $this->service(ImagesOfEveryOrganization::class),
                $this->service(TenantContext::class),
            );

            try {
                $failing->delete($identifier);
                self::fail('an unreachable substrate must not report a completed deletion');
            } catch (ImageStorageException) {
                // expected — what matters is the state it leaves behind.
            }

            $entityManager->clear();

            $this->assertTrue(
                $this->rowFor($entityManager, $identifier),
                'the row is the retry handle',
            );
            $this->assertSame('canonical bytes under test', $storage->read($identifier), 'and the bytes are untouched');

            // The retry, now that the substrate is back, completes the protocol.
            $deleteImage->delete($identifier);
            $entityManager->clear();

            $this->assertObjectIsGone($storage, $identifier);
            $this->assertFalse($this->rowFor($entityManager, $identifier));
        });
    }

    public function testARequestOfAnotherOrganizationReleasesNeitherHalf(): void
    {
        $this->withDeletion(function (
            DeleteImage $deleteImage,
            ImageStorage $storage,
            EntityManagerInterface $entityManager,
        ): void {
            $identifier = $this->seed($storage, $entityManager);
            $this->service(ScopedTenantContext::class)->enter(FixedTenantContext::OTHER_ORGANIZATION_ID);

            try {
                $deleteImage->delete($identifier);
                self::fail('a request of one organization must not end the image of another');
            } catch (ImageOfAnotherOrganization) {
                // expected — what matters is what it left.
            }

            $this->assertTrue($this->rowFor($entityManager, $identifier));
            $this->assertSame('canonical bytes under test', $storage->read($identifier));
        });
    }

    #[DataProvider('provideAReleaseEndsAnImageItsRequesterMayEndCases')]
    public function testAReleaseEndsAnImageItsRequesterMayEnd(?string $owner, ?string $requester): void
    {
        $this->withDeletion(function (
            DeleteImage $deleteImage,
            ImageStorage $storage,
            EntityManagerInterface $entityManager,
        ) use (
            $owner,
            $requester,
        ): void {
            $identifier = $this->seed($storage, $entityManager, $owner);
            $this->service(ScopedTenantContext::class)->enter($requester);

            $deleteImage->delete($identifier);

            $this->assertObjectIsGone($storage, $identifier);
            $this->assertFalse($this->rowFor($entityManager, $identifier));
        });
    }

    /**
     * @return iterable<string, array{string|null, string|null}>
     */
    public static function provideAReleaseEndsAnImageItsRequesterMayEndCases(): iterable
    {
        yield "a person's, asked for in the session of a company" => [null, FixedTenantContext::ORGANIZATION_ID];

        yield "a person's, asked for by an erasure that acts for nobody" => [null, null];

        yield "a company's, asked for by a message that names none" => [FixedTenantContext::ORGANIZATION_ID, null];
    }

    private function seed(
        ImageStorage $storage,
        EntityManagerInterface $entityManager,
        ?string $organizationId = FixedTenantContext::ORGANIZATION_ID,
    ): ImageId {
        $identifier = ImageId::generate();
        $this->seeded[] = $identifier->toString();
        $storage->store($identifier, 'canonical bytes under test');
        $this->service(ImageRepository::class)->save(
            new Image($identifier, $organizationId, \str_repeat('a', 64), 'image/png', 24, 24, 512),
        );
        $entityManager->clear();

        $this->assertSame(
            'canonical bytes under test',
            $storage->read($identifier),
            'seed the object before asserting its absence',
        );
        $this->assertTrue(
            $this->rowFor($entityManager, $identifier),
            'seed the row before asserting its absence',
        );

        return $identifier;
    }

    private function assertObjectIsGone(ImageStorage $storage, ImageId $identifier): void
    {
        try {
            $storage->read($identifier);
            $this->fail('the stored object is still there');
        } catch (ImageStorageException $imageStorageException) {
            $this->assertSame('storage_confirmed_absence', $imageStorageException->storageFailure()->value);
        }
    }

    private function rowFor(EntityManagerInterface $entityManager, ImageId $identifier): bool
    {
        return OwnerConnection::beside($entityManager->getConnection())->fetchOne(
            'SELECT COUNT(*) FROM image WHERE id = ?',
            [$identifier->toString()],
        ) > 0;
    }

    private function storageRootedAt(string $root): FlysystemImageStorage
    {
        return LocalImageStorages::rootedAt($root);
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $id
     *
     * @return T
     */
    private function service(string $id): object
    {
        $service = self::getContainer()->get($id);
        $this->assertInstanceOf($id, $service);

        return $service;
    }

    /**
     * @param callable(DeleteImage, ImageStorage, EntityManagerInterface): void $work
     */
    private function withDeletion(callable $work): void
    {
        self::bootKernel();
        $this->enterOrganization();

        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $this->assertInstanceOf(EntityManagerInterface::class, $entityManager);

        $storage = $this->storageRootedAt($this->root);
        $deleteImage = new DeleteImage(
            $storage,
            $this->service(ImagesOfEveryOrganization::class),
            $this->service(TenantContext::class),
        );

        // Committed, because the release writes on a connection of its own and sees nothing else.
        $owner = OwnerConnection::beside($entityManager->getConnection());

        try {
            $work($deleteImage, $storage, $entityManager);
        } finally {
            foreach ($this->seeded as $created) {
                $owner->executeStatement('DELETE FROM image WHERE id = ?', [$created]);
            }
        }
    }
}
