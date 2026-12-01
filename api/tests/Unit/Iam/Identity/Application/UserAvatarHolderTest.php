<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Iam\Identity\Application;

use Erpify\Iam\Identity\Application\FulfilIdentityErasure;
use Erpify\Iam\Identity\Application\UserAvatarHolder;
use Erpify\Iam\Identity\Application\UserFinder;
use Erpify\Iam\Identity\Domain\Exception\UserNotFound;
use Erpify\Shared\Audit\Domain\AuditLevel;
use Erpify\Shared\ErrorContract\Domain\Exception\NotFound;
use Erpify\Shared\Images\Domain\ImageId;
use Erpify\Tests\Unit\Iam\Identity\Domain\Entity\Mother\UserMother;
use Erpify\Tests\Unit\Shared\Audit\Infrastructure\Double\RecordingAuditLogger;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The user as the owner of one image: it reads under the lock, attaches onto the instance that lock loaded, an absent
 * user is the user's own 404 — the marker the compensation catches, never `null` — and every attach leaves exactly
 * one `UserAvatar` audit row naming the user and never the image.
 *
 * @internal
 */
#[CoversClass(UserAvatarHolder::class)]
final class UserAvatarHolderTest extends TestCase
{
    private const string AVATAR = '0190b1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5c';

    private const string OTHER_AVATAR = '0190b1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5d';

    public function testReadsTheHeldIdUnderTheLock(): void
    {
        $user = UserMother::create();
        $user->changeAvatar(self::AVATAR);

        $repository = new InMemoryUserRepository($user);

        $held = $this->holder($repository, new RecordingAuditLogger())->lockAndRead(UserMother::DEFAULT_ID);

        $this->assertInstanceOf(ImageId::class, $held);
        $this->assertSame(self::AVATAR, $held->toString());
        $this->assertSame([UserMother::DEFAULT_ID], $repository->forUpdateCalls);
    }

    public function testAnAvatarlessUserReadsNull(): void
    {
        $holder = $this->holder(new InMemoryUserRepository(UserMother::create()), new RecordingAuditLogger());

        $this->assertNull($holder->lockAndRead(UserMother::DEFAULT_ID));
    }

    public function testAnAbsentUserIsTheUsersOwnNotFoundNeverNull(): void
    {
        $holder = $this->holder(new InMemoryUserRepository(), new RecordingAuditLogger());

        try {
            $holder->lockAndRead(UserMother::DEFAULT_ID);
            $this->fail('An absent user must not read as one that holds nothing.');
        } catch (UserNotFound $userNotFound) {
            $implemented = \class_implements($userNotFound);
            $this->assertContains(NotFound::class, $implemented, 'the marker the compensation catches');
        }
    }

    public function testAttachPointsTheUserAtTheNewIdSavesItAndAuditsEachOperationOnce(): void
    {
        $user = UserMother::create();
        $repository = new InMemoryUserRepository($user);
        $auditLogger = new RecordingAuditLogger();
        $holder = $this->holder($repository, $auditLogger);

        $holder->attach(UserMother::DEFAULT_ID, ImageId::fromString(self::AVATAR));
        $this->assertSame(self::AVATAR, $user->getAvatarImageId());

        $holder->attach(UserMother::DEFAULT_ID, ImageId::fromString(self::OTHER_AVATAR));
        $this->assertSame(self::OTHER_AVATAR, $user->getAvatarImageId());

        $holder->attach(UserMother::DEFAULT_ID, null);
        $this->assertNull($user->getAvatarImageId());

        $this->assertSame([$user, $user, $user], $repository->saved);
        $this->assertSame(
            [UserAvatarHolder::SET_ACTION, UserAvatarHolder::REPLACED_ACTION, UserAvatarHolder::REMOVED_ACTION],
            \array_column($auditLogger->records, 'action'),
        );
    }

    public function testEachRowIsASecurityRowOfTheAvatarTypeNamingTheUserAndNoImage(): void
    {
        $auditLogger = new RecordingAuditLogger();
        $holder = $this->holder(new InMemoryUserRepository(UserMother::create()), $auditLogger);

        $holder->attach(UserMother::DEFAULT_ID, ImageId::fromString(self::AVATAR));

        $this->assertCount(1, $auditLogger->records);
        $record = $auditLogger->records[0];
        $this->assertSame(AuditLevel::SECURITY, $record['level']);
        $this->assertSame(FulfilIdentityErasure::AVATAR_RESOURCE_TYPE, $record['resource']?->type);
        $this->assertSame(UserMother::DEFAULT_ID, $record['resource']->id);
        $this->assertSame([], $record['metadata'], 'a row that carried the image id would pin a face to a moment');
        $this->assertStringNotContainsString(self::AVATAR, \serialize($record));
    }

    public function testAttachOnAVanishedUserIsNotFoundAndWritesNoRow(): void
    {
        $auditLogger = new RecordingAuditLogger();

        try {
            $this->holder(new InMemoryUserRepository(), $auditLogger)
                ->attach(UserMother::DEFAULT_ID, ImageId::generate())
            ;
            $this->fail('A vanished user must not be attached to.');
        } catch (UserNotFound) {
            $this->assertSame([], $auditLogger->records);
        }
    }

    public function testAFailingAuditWriteFailsTheAttachSoItCannotCommitWithoutItsRow(): void
    {
        $auditLogger = new RecordingAuditLogger();
        $auditLogger->failOnLog = true;

        $holder = $this->holder(new InMemoryUserRepository(UserMother::create()), $auditLogger);

        $this->expectExceptionMessageIsOrContains('Audit trail unavailable.');

        $holder->attach(UserMother::DEFAULT_ID, ImageId::generate());
    }

    private function holder(InMemoryUserRepository $repository, RecordingAuditLogger $auditLogger): UserAvatarHolder
    {
        return new UserAvatarHolder($repository, new UserFinder($repository), $auditLogger);
    }
}
