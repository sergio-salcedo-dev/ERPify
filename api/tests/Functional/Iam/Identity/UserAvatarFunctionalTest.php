<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Iam\Identity;

use Closure;
use Doctrine\DBAL\Exception\DriverException;
use Erpify\Iam\Identity\Application\EraseIdentitySubject;
use Erpify\Iam\Identity\Application\UserAvatarHolder;
use Erpify\Iam\Identity\Domain\Entity\User;
use Erpify\Iam\Identity\Domain\Exception\UserNotFound;
use Erpify\Iam\Identity\Domain\Repository\UserRepository;
use Erpify\Shared\Images\Application\DeleteImage;
use Erpify\Shared\Images\Domain\ImageId;
use Erpify\Shared\Images\Domain\Repository\ImagesOfEveryOrganization;
use Erpify\Shared\Images\Domain\Storage\ImageBytesNotFound;
use Erpify\Shared\Persistence\Application\TransactionManager;
use Erpify\Shared\Tenancy\Application\TenantContext;
use Erpify\Shared\Uuid\Domain\Uuid;
use Erpify\Tests\Double\Tenancy\FixedTenantContext;
use Erpify\Tests\Functional\Backoffice\Bank\Fixtures\BeforeNthUnitTransactionManager;
use Erpify\Tests\Functional\Iam\Identity\Fixtures\UserAvatarRig;
use Erpify\Tests\Functional\ResolvesContainerServices;
use Erpify\Tests\Functional\SeatsAnOrganization;
use Erpify\Tests\Functional\Shared\Images\Fixtures\FailingAfterWorkTransactionManager;
use Erpify\Tests\Unit\Shared\Images\Infrastructure\LocalImageStorages;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * A user as the owner of their avatar, over the REAL substrates: the ORM holder, the transaction manager, Postgres, the
 * audit writer, the publish guard and the Doctrine transport. What the unit tests prove in order, this proves in
 * effect, and above all what only a second connection can show — what committed, what a rollback took back, what a
 * lock made wait.
 *
 * **Races are driven by placing one writer's whole transaction in the window between two steps of the other**, which
 * needs no second process. The outcome that follows is the one the identity row lock decides, and it is read from the
 * persisted owner row, the committed audit rows and the ids queued for release.
 *
 * Every case commits, so the fixtures are removed by hand in `tearDown()` however the case ends.
 *
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 * @SuppressWarnings("PHPMD.TooManyPublicMethods")
 */
#[CoversClass(UserAvatarHolder::class)]
#[CoversClass(EraseIdentitySubject::class)]
final class UserAvatarFunctionalTest extends KernelTestCase
{
    use ResolvesContainerServices;
    use SeatsAnOrganization;
    use UserAvatarRig;

    #[Override]
    protected function setUp(): void
    {
        $this->bootRig();
    }

    protected function tearDown(): void
    {
        $this->tearDownRig();

        parent::tearDown();
    }

    /**
     * Each write leaves exactly one committed `UserAvatar` row, in the transaction of the mutation, and none of them
     * carries the image id.
     */
    #[Test]
    public function eachWriteLeavesOneCommittedAuditRowThatNamesNoImage(): void
    {
        $userId = $this->seedUser(null);
        $attachment = $this->attachment();
        $holder = $this->holder();

        $first = $attachment->replace($holder, $userId, $this->png())->toString();
        $second = $attachment->replace($holder, $userId, $this->png())->toString();
        $attachment->remove($holder, $userId);
        $attachment->remove($holder, $userId);

        $this->assertSame(
            [UserAvatarHolder::SET_ACTION, UserAvatarHolder::REPLACED_ACTION, UserAvatarHolder::REMOVED_ACTION],
            $this->avatarAuditActions($userId),
            'a removal of nothing writes no row',
        );
        $this->assertNull($this->heldBy($userId));
        $this->assertSame(1, $this->queuedFor($first));
        $this->assertSame(1, $this->queuedFor($second));

        $rows = $this->outside->fetchFirstColumn(
            'SELECT metadata::text FROM audit_log WHERE resource_type = ? AND resource_id = ?',
            ['UserAvatar', $userId],
        );
        $this->assertCount(3, $rows);

        foreach ($rows as $metadata) {
            $this->assertIsString($metadata);
            $this->assertStringNotContainsString($first, $metadata);
            $this->assertStringNotContainsString($second, $metadata);
        }
    }

    /**
     * Storing the image acts for nobody while the session acts for a company; attaching it does not. Until the unit
     * that attaches ends nobody else sees the user, the audit row or the release of the old image, and then all three.
     */
    #[Test]
    public function anAvatarSetInTheSessionOfAnOrganizationCommitsWithItsAuditRowAndItsRelease(): void
    {
        $old = Uuid::generate();
        $userId = $this->seedUser($old);
        $this->enterOrganization();
        $committed = fn (): array => [
            'held' => $this->heldBy($userId),
            'audited' => \count($this->avatarAuditActions($userId)),
            'released' => $this->queuedFor($old),
        ];
        $seen = [];
        $manager = new readonly class ($this->transactions(), static function () use (&$seen, $committed): void {
            $seen[] = $committed();
        }) implements TransactionManager {
            public function __construct(private TransactionManager $inner, private Closure $atTheEndOfEachUnit)
            {
            }

            #[Override]
            public function transactional(callable $operation): mixed
            {
                return $this->inner->transactional(function () use ($operation): mixed {
                    $result = $operation();
                    ($this->atTheEndOfEachUnit)();

                    return $result;
                });
            }
        };

        $new = $this->attachment($manager)->replace($this->holder(), $userId, $this->png())->toString();

        $untouched = ['held' => $old, 'audited' => 0, 'released' => 0];
        $this->assertSame([$untouched, $untouched], $seen);
        $this->assertSame(['held' => $new, 'audited' => 1, 'released' => 1], $committed());
        $this->assertSame(
            [$new => null],
            $this->outside->fetchAllKeyValue('SELECT id, organization_id FROM image WHERE id = ?', [$new]),
            'the picture of a person is of no organization',
        );
    }

    /** Whichever organization the erasure runs for, what it queues reaches the picture, which is of none. */
    #[Test]
    public function anErasureInTheContextOfAnotherOrganizationReleasesTheAvatar(): void
    {
        $userId = $this->seedUser(null);
        $this->enterOrganization();
        $avatar = $this->attachment()->replace($this->holder(), $userId, $this->png())->toString();
        $this->enterOrganization(FixedTenantContext::OTHER_ORGANIZATION_ID);

        $this->assertSame(1, $this->erasure()->execute($userId)->avatarReleaseQueued);
        $this->assertSame(1, $this->queuedFor($avatar));

        $storage = LocalImageStorages::rootedAt($this->root);
        (new DeleteImage(
            $storage,
            $this->service(ImagesOfEveryOrganization::class),
            $this->service(TenantContext::class),
        ))->delete(ImageId::fromString($avatar));

        $this->assertSame([], $this->mintedImageIds());
        $this->expectException(ImageBytesNotFound::class);

        $storage->read(ImageId::fromString($avatar));
    }

    /**
     * The attach unit fails after its work: the user, the audit row and the queued release of the old id are rolled
     * back, Doctrine closes the manager, the transaction manager resets it, and the compensation then reads the user
     * through the ORM holder on the NEW manager. The new id is released once, the old one is not, and no audit row
     * outlives the rollback.
     */
    #[Test]
    public function aFailureAfterTheMintRollsBackAndTheOrmHolderStillReleasesTheNewIdAfterTheManagerReset(): void
    {
        $old = Uuid::generate();
        $userId = $this->seedUser($old);
        $unitOfWorkBefore = $this->entityManager->getUnitOfWork();
        $manager = new FailingAfterWorkTransactionManager($this->transactions(), 2);

        try {
            $this->attachment($manager)->replace($this->holder(), $userId, $this->png());
            $this->fail('the failure after the work must propagate');
        } catch (RuntimeException $runtimeException) {
            $this->assertStringContainsString('after its work', $runtimeException->getMessage());
        }

        $this->assertNotSame($unitOfWorkBefore, $this->entityManager->getUnitOfWork(), 'the manager was really reset');
        $this->assertTrue($this->entityManager->isOpen());

        $minted = $this->mintedImageIds();
        $this->assertCount(1, $minted);
        $this->assertSame($old, $this->heldBy($userId), 'the user row is as it was');
        $this->assertSame([], $this->avatarAuditActions($userId), 'the audit row rolled back with the write');
        $this->assertSame(0, $this->queuedFor($old), 'the old id was never released');
        $this->assertSame(1, $this->queuedFor($minted[0]), 'the new id is, once');
    }

    /**
     * Erasure takes the identity lock first: the replace had minted its image but not yet attached it, so the attach
     * unit finds the user gone — the user's own 404 — and the compensation releases the NEW id. The old one was
     * released by the erasure that won, and no avatar row was written for a user who no longer exists.
     */
    #[Test]
    public function aReplaceThatLosesToAnErasureIsNotFoundAndReleasesItsNewIdWhileTheErasureReleasesTheOldOne(): void
    {
        $old = Uuid::generate();
        $userId = $this->seedUser($old);
        $manager = new BeforeNthUnitTransactionManager($this->transactions(), 2, function () use ($userId): void {
            $this->erasure()->execute($userId);
        });

        try {
            $this->attachment($manager)->replace($this->holder(), $userId, $this->png());
            $this->fail('the identity was erased first, so the replace is a 404');
        } catch (UserNotFound $userNotFound) {
            $this->assertSame('user-not-found', $userNotFound->type());
        }

        $minted = $this->mintedImageIds();
        $this->assertCount(1, $minted);
        $this->assertSame(0, $this->userRows($userId), 'the identity is gone');
        $this->assertSame([], $this->avatarAuditActions($userId));
        $this->assertSame(1, $this->queuedFor($old), 'the erasure released what the user held');
        $this->assertSame(1, $this->queuedFor($minted[0]), 'the lost replace released its own image');
        $this->assertSame(2, $this->queuedTotal());
    }

    /**
     * Replace first, for real: a whole `ImageAttachment::replace` commits between two units of the erasing caller, so
     * the erasure reads the id the replace attached. Each id is queued exactly once and the held id is never destroyed
     * under the user.
     */
    #[Test]
    public function anErasureThatFollowsARealReplaceReleasesEachIdOnce(): void
    {
        $original = Uuid::generate();
        $userId = $this->seedUser($original);
        $attached = $this->attachment()->replace($this->holder(), $userId, $this->png())->toString();

        $result = $this->erasure()->execute($userId);

        $this->assertTrue($result->identityErased);
        $this->assertSame(1, $result->avatarReleaseQueued);
        $this->assertSame(0, $this->userRows($userId));
        $this->assertSame(1, $this->queuedFor($original), 'the replace released what the user held');
        $this->assertSame(1, $this->queuedFor($attached), 'the erasure released what the replace attached');
        $this->assertSame(2, $this->queuedTotal());
    }

    /**
     * Two replaces of one user, the second whole inside the window of the first: one live image, one release per
     * replaced id, and one audit row per write.
     */
    #[Test]
    public function twoReplacesRacingLeaveOneLiveImageAndOneReleasePerReplacedId(): void
    {
        $old = Uuid::generate();
        $userId = $this->seedUser($old);
        $winner = null;
        $racer = function () use ($userId, &$winner): void {
            $winner = $this->attachment()->replace($this->holder(), $userId, $this->png())->toString();
        };
        $manager = new BeforeNthUnitTransactionManager($this->transactions(), 2, $racer);

        $last = $this->attachment($manager)->replace($this->holder(), $userId, $this->png())->toString();

        $this->assertIsString($winner);
        $this->assertNotSame($winner, $last);
        $this->assertSame($last, $this->heldBy($userId), 'one live image: the one the user holds');
        $this->assertSame(1, $this->queuedFor($old), 'the original was released once');
        $this->assertSame(1, $this->queuedFor($winner), 'the winner was replaced, so released once');
        $this->assertSame(0, $this->queuedFor($last), 'the held one is not released');
        $this->assertSame(2, $this->queuedTotal());
        $this->assertCount(2, $this->avatarAuditActions($userId));
    }

    /**
     * A rolled-back erasure queues nothing: the release is an outbox insert inside the transaction that removes the
     * row, so when that unit fails after its work both are undone.
     */
    #[Test]
    public function aRolledBackErasureQueuesNoReleaseAndKeepsTheUser(): void
    {
        $avatar = Uuid::generate();
        $userId = $this->seedUser($avatar);
        $connection = $this->entityManager->getConnection();
        $connection->beginTransaction();

        try {
            $result = $this->erasure()->execute($userId);
            $this->assertSame(1, $result->avatarReleaseQueued);
        } finally {
            $connection->rollBack();
        }

        $this->assertSame(1, $this->userRows($userId), 'the identity survived the rollback');
        $this->assertSame($avatar, $this->heldBy($userId));
        $this->assertSame(0, $this->queuedTotal(), 'no release outlived the rolled-back erasure');
    }

    #[Test]
    public function erasingAnIdentityWithoutAnAvatarQueuesNothing(): void
    {
        $userId = $this->seedUser(null);

        $result = $this->erasure()->execute($userId);

        $this->assertTrue($result->identityErased);
        $this->assertSame(0, $result->avatarReleaseQueued);
        $this->assertSame(0, $this->queuedTotal());
    }

    /**
     * The lock the whole protocol rests on is a real row lock: while one transaction holds the user through
     * `findByIdForUpdate()`, a second connection cannot take it, and once that transaction ends it can. The races
     * above run one writer inside the other's window on one connection, so they prove the refresh, never the lock.
     */
    #[Test]
    public function theLockingReadHoldsTheUserRowAgainstASecondConnectionUntilItsTransactionEnds(): void
    {
        $userId = $this->seedUser(null);
        $connection = $this->entityManager->getConnection();
        $connection->beginTransaction();

        try {
            $this->assertInstanceOf(User::class, $this->service(UserRepository::class)->findByIdForUpdate($userId));
            $this->assertSame('55P03', $this->lockStateFromOutside($userId), 'the locking read took no row lock');
        } finally {
            $connection->rollBack();
        }

        $this->assertNull($this->lockStateFromOutside($userId), 'the row stayed locked after the transaction ended');
    }

    /**
     * @return string|null the SQLSTATE a non-waiting lock attempt from the second connection failed with, or null
     *                     when it took the lock
     */
    private function lockStateFromOutside(string $userId): ?string
    {
        try {
            $this->outside->fetchOne('SELECT 1 FROM identity_user WHERE id = ? FOR UPDATE NOWAIT', [$userId]);
        } catch (DriverException $driverException) {
            return $driverException->getSQLState();
        }

        return null;
    }
}
