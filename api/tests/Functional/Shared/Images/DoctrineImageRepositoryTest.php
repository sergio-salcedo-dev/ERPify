<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Shared\Images;

use Closure;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\ORM\EntityManagerInterface;
use Erpify\Backoffice\Bank\Domain\Entity\Bank;
use Erpify\Shared\Images\Domain\DerivativeOrigin;
use Erpify\Shared\Images\Domain\Entity\Image;
use Erpify\Shared\Images\Domain\ImageId;
use Erpify\Shared\Images\Domain\Repository\ImageRepository;
use Erpify\Shared\Images\Infrastructure\Persistence\Doctrine\DoctrineImageRepository;
use Erpify\Shared\Persistence\Domain\Exception\ConcurrentUniqueWrite;
use Erpify\Shared\Uuid\Domain\Uuid;
use Erpify\Tests\Double\Tenancy\FixedTenantContext;
use Erpify\Tests\Functional\SeatsAnOrganization;
use Erpify\Tests\Support\Database\OwnerConnection;
use Erpify\Tests\Unit\Backoffice\Bank\Domain\Entity\Mother\BankMother;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The lifecycle port against real Postgres.
 *
 * Every case runs inside a transaction that is always rolled back — the suite has no DAMA
 * auto-rollback and shares the dev database connection.
 *
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects") one adapter against both roles, and the rows it must leave alone
 */
#[CoversClass(DoctrineImageRepository::class)]
final class DoctrineImageRepositoryTest extends KernelTestCase
{
    use SeatsAnOrganization;

    public function testItSavesAnImageAndFindsItBackByItsIdentity(): void
    {
        $this->withRepository(function (ImageRepository $repository, EntityManagerInterface $entityManager): void {
            $imageId = ImageId::generate();
            $repository->save(new Image(
                $imageId,
                FixedTenantContext::ORGANIZATION_ID,
                \str_repeat('c', 64),
                'image/png',
                32,
                32,
                512,
            ));

            $entityManager->clear();

            $found = $repository->find(FixedTenantContext::ORGANIZATION_ID, $imageId);

            $this->assertInstanceOf(Image::class, $found);
            $this->assertTrue($imageId->equals($found->id()));
        });
    }

    /**
     * `null` means the row is confirmed absent, and only that. A database failure is an exception, so a
     * caller can never read "I could not look" as "it is not there" — which on the deletion path would
     * turn a broken connection into a confirmed erasure.
     */
    public function testFindingAnAbsentIdentityAnswersNullRatherThanFailing(): void
    {
        $this->withRepository(function (ImageRepository $repository): void {
            $this->assertNotInstanceOf(
                Image::class,
                $repository->find(FixedTenantContext::ORGANIZATION_ID, ImageId::generate()),
            );
        });
    }

    public function testAnImageOfAnotherOrganizationReadsAsOneThatDoesNotExist(): void
    {
        $this->withRepository(function (ImageRepository $repository, EntityManagerInterface $entityManager): void {
            $theirs = ImageId::generate();
            $this->seatOrganization(FixedTenantContext::OTHER_ORGANIZATION_ID);
            $this->rowSecurity()->actingFor(
                FixedTenantContext::OTHER_ORGANIZATION_ID,
                static fn () => $repository->save(self::image($theirs, FixedTenantContext::OTHER_ORGANIZATION_ID)),
            );
            $entityManager->clear();

            $this->assertNotInstanceOf(Image::class, $repository->find(FixedTenantContext::ORGANIZATION_ID, $theirs));
            // Under the policy alone: the predicate names the owner and the connection acts for somebody else.
            $this->assertNotInstanceOf(
                Image::class,
                $repository->find(FixedTenantContext::OTHER_ORGANIZATION_ID, $theirs),
            );
            $this->assertNotInstanceOf(Image::class, $repository->findOfNobody($theirs), "nor is it a person's");
        });
    }

    public function testAnImageOfNobodyIsReadAsSuchAndNeverAsAnOrganizations(): void
    {
        $this->withRepository(function (ImageRepository $repository, EntityManagerInterface $entityManager): void {
            $imageId = ImageId::generate();
            $repository->save(self::image($imageId, null));
            $entityManager->clear();

            $found = $repository->findOfNobody($imageId);

            $this->assertInstanceOf(Image::class, $found);
            $this->assertNull($found->organizationId());
            $entityManager->clear();
            $this->assertInstanceOf(
                Image::class,
                $this->rowSecurity()->actingFor(
                    FixedTenantContext::OTHER_ORGANIZATION_ID,
                    static fn (): ?Image => $repository->findOfNobody($imageId),
                ),
                'whichever organization its person is in',
            );
            $entityManager->clear();
            $this->assertNotInstanceOf(Image::class, $repository->find(FixedTenantContext::ORGANIZATION_ID, $imageId));
            $this->assertSame([], $entityManager->getConnection()->fetchFirstColumn(
                'SELECT id FROM image WHERE id = ?',
                [$imageId->toString()],
            ), 'the policy shows it to no statement that has not proven its id');
        });
    }

    public function testAnImageOfNobodyIsRefusedWhileAnythingElseWaitsToBeWritten(): void
    {
        $this->withRepository(function (ImageRepository $repository, EntityManagerInterface $entityManager): void {
            $entityManager->persist(self::image(ImageId::generate(), FixedTenantContext::ORGANIZATION_ID));

            $this->expectException(LogicException::class);
            $this->expectExceptionMessageIsOrContains('An image of nobody is written alone');

            $repository->save(self::image(ImageId::generate(), null));
        });
    }

    /**
     * @param Closure(EntityManagerInterface, Bank): void $change
     */
    #[DataProvider('provideAnImageOfNobodyIsRefusedWhileARowOfAnOrganizationWaitsCases')]
    public function testAnImageOfNobodyIsRefusedWhileARowOfAnOrganizationWaits(Closure $change): void
    {
        $this->withRepository(function (
            ImageRepository $repository,
            EntityManagerInterface $entityManager,
        ) use ($change): void {
            $bank = BankMother::drained(Uuid::generate(), 'Waiting ' . Uuid::generate(), 'WAITING');
            $entityManager->persist($bank);
            $entityManager->flush();
            $change($entityManager, $bank);

            $this->expectException(LogicException::class);
            $this->expectExceptionMessageIsOrContains('An image of nobody is written alone');

            $repository->save(self::image(ImageId::generate(), null));
        });
    }

    /**
     * @return iterable<string, array{Closure(EntityManagerInterface, Bank): void}>
     */
    public static function provideAnImageOfNobodyIsRefusedWhileARowOfAnOrganizationWaitsCases(): iterable
    {
        yield 'changed' => [
            static function (EntityManagerInterface $entityManager, Bank $bank): void {
                $bank->changeLogo(Uuid::generate());
            },
        ];
        yield 'removed' => [
            static function (EntityManagerInterface $entityManager, Bank $bank): void {
                $entityManager->remove($bank);
            },
        ];
    }

    public function testAnOrganizationsImageIsRefusedOnAConnectionThatActsForNobody(): void
    {
        $this->withRepository(function (ImageRepository $repository): void {
            $this->expectException(DriverException::class);
            $this->expectExceptionMessageIsOrContains('row-level security');

            $this->rowSecurity()->actingForNobody(
                static fn () => $repository->save(
                    self::image(ImageId::generate(), FixedTenantContext::ORGANIZATION_ID),
                ),
            );
        });
    }

    /**
     * Asked as the owner, whom no policy holds: behind one, a statement that forgot whose image it reads answers as if
     * it had said it.
     */
    public function testEveryReadSaysWhoseImageItAsksFor(): void
    {
        self::bootKernel();
        $this->seatOrganization();
        $this->seatOrganization(FixedTenantContext::OTHER_ORGANIZATION_ID);
        $application = self::getContainer()->get(EntityManagerInterface::class);
        $this->assertInstanceOf(EntityManagerInterface::class, $application);
        $entityManager = OwnerConnection::entityManagerBeside($application);
        $repository = new DoctrineImageRepository($entityManager, $this->rowSecurity());
        $origin = new DerivativeOrigin('Documents.Document', Uuid::generate());
        $mine = ImageId::generate();
        $theirs = ImageId::generate();
        $nobodys = ImageId::generate();
        $entityManager->beginTransaction();

        try {
            $repository->save(self::image($mine, FixedTenantContext::ORGANIZATION_ID, $origin));
            $repository->save(self::image($theirs, FixedTenantContext::OTHER_ORGANIZATION_ID, $origin));
            $repository->save(self::image($nobodys, null));
            $entityManager->clear();

            foreach (
                [
                    [FixedTenantContext::ORGANIZATION_ID, $mine, $theirs],
                    [FixedTenantContext::OTHER_ORGANIZATION_ID, $theirs, $mine],
                ] as [$organizationId, $own, $foreign]
            ) {
                $this->assertInstanceOf(Image::class, $repository->find($organizationId, $own));
                $this->assertNotInstanceOf(Image::class, $repository->find($organizationId, $foreign));
                $this->assertNotInstanceOf(Image::class, $repository->find($organizationId, $nobodys));
                $this->assertNotInstanceOf(Image::class, $repository->findOfNobody($own));
                $part = $repository->findByOriginPart($organizationId, $origin, 1);
                $this->assertSame($own->toString(), $part?->id()->toString());
                $ids = $repository->idsByOrigin($organizationId, $origin, 10);
                $this->assertSame(
                    [$own->toString()],
                    \array_map(static fn (ImageId $id): string => $id->toString(), $ids),
                );
            }

            $this->assertInstanceOf(Image::class, $repository->findOfNobody($nobodys));
        } finally {
            $entityManager->rollback();
        }
    }

    /**
     * Identity is unique by construction, and the primary key is what makes a collision fail rather than
     * silently overwrite. It must fail TRANSLATED: the driver's own message names the offending key value,
     * and that text reaches `messenger_messages` through `ErrorDetailsStamp` and Sentry, neither of which
     * any erasure path can reach.
     */
    public function testASecondImageUnderTheSameIdentityIsRefusedAndTranslated(): void
    {
        $this->withRepository(function (ImageRepository $repository, EntityManagerInterface $entityManager): void {
            $imageId = ImageId::generate();
            $repository->save(new Image(
                $imageId,
                FixedTenantContext::ORGANIZATION_ID,
                \str_repeat('e', 64),
                'image/png',
                8,
                8,
                64,
            ));

            $entityManager->clear();

            $this->expectException(ConcurrentUniqueWrite::class);
            $repository->save(new Image(
                $imageId,
                FixedTenantContext::ORGANIZATION_ID,
                \str_repeat('f', 64),
                'image/jpeg',
                9,
                9,
                81,
            ));
        });
    }

    private static function image(ImageId $id, ?string $organizationId, ?DerivativeOrigin $origin = null): Image
    {
        $part = $origin instanceof DerivativeOrigin ? 1 : null;

        return new Image($id, $organizationId, \str_repeat('d', 64), 'image/webp', 16, 16, 256, $origin, $part);
    }

    /**
     * @param callable(ImageRepository, EntityManagerInterface): void $work
     */
    private function withRepository(callable $work): void
    {
        self::bootKernel();
        $this->enterOrganization();

        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $this->assertInstanceOf(EntityManagerInterface::class, $entityManager);

        $repository = new DoctrineImageRepository($entityManager, $this->rowSecurity());
        $connection = $entityManager->getConnection();
        $connection->beginTransaction();

        try {
            $work($repository, $entityManager);
        } finally {
            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }
        }
    }
}
