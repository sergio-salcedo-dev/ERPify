<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Iam\Identity\Application;

use Erpify\Iam\Identity\Application\EraseIdentitySubject;
use Erpify\Shared\Images\Domain\Event\ImageDeletionRequested;
use Erpify\Tests\Unit\Iam\Identity\Domain\Entity\Mother\UserMother;
use Erpify\Tests\Unit\Shared\Crypto\InMemoryKeystore;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * What erasing an identity does with the avatar it holds: the id is read from the row loaded UNDER its lock, its
 * release is queued inside the transaction that removes the row, and a user who holds none queues nothing. What is
 * reported is a request QUEUED — the bytes stay retrievable until the queue drains.
 *
 * @internal
 */
#[CoversClass(EraseIdentitySubject::class)]
final class EraseIdentitySubjectAvatarTest extends TestCase
{
    private const string AVATAR = '0190b1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5c';

    public function testQueuesTheReleaseOfTheHeldAvatarInTheTransactionThatRemovesTheRow(): void
    {
        $user = UserMother::create();
        $user->changeAvatar(self::AVATAR);

        $users = new InMemoryUserRepository($user);
        $transactions = new DepthRecordingTransactionManager();
        $bus = new DepthObservingEventBus($transactions);

        $result = $this->useCase($users, $transactions, $bus)->execute(UserMother::DEFAULT_ID);

        $this->assertTrue($result->identityErased);
        $this->assertSame(1, $result->avatarReleaseQueued);
        $this->assertTrue($users->removeCalled);
        $this->assertCount(1, $bus->published);
        $this->assertInstanceOf(ImageDeletionRequested::class, $bus->published[0]);
        $this->assertSame(self::AVATAR, $bus->published[0]->aggregateId());
        $this->assertSame([1], $bus->depths, 'published inside the unit of work, never after it');
        $this->assertTrue($result->erasedAnything());
    }

    public function testReadsTheIdentityUnderItsRowLockSoAReplacedAvatarIsTheOneReleased(): void
    {
        $user = UserMother::create();
        $user->changeAvatar(self::AVATAR);

        $users = new InMemoryUserRepository($user);

        $transactions = new DepthRecordingTransactionManager();

        $bus = new DepthObservingEventBus($transactions);

        $this->useCase($users, $transactions, $bus)->execute(UserMother::DEFAULT_ID);

        $this->assertSame([UserMother::DEFAULT_ID], $users->forUpdateCalls);
    }

    public function testAUserWhoHoldsNoAvatarQueuesNothing(): void
    {
        $transactions = new DepthRecordingTransactionManager();
        $bus = new DepthObservingEventBus($transactions);

        $result = $this->useCase(new InMemoryUserRepository(UserMother::create()), $transactions, $bus)
            ->execute(UserMother::DEFAULT_ID)
        ;

        $this->assertTrue($result->identityErased);
        $this->assertSame(0, $result->avatarReleaseQueued);
        $this->assertSame([], $bus->published);
    }

    public function testAnAbsentIdentityQueuesNothingAndErasesNothing(): void
    {
        $transactions = new DepthRecordingTransactionManager();
        $bus = new DepthObservingEventBus($transactions);

        $result = $this->useCase(new InMemoryUserRepository(), $transactions, $bus)->execute(UserMother::DEFAULT_ID);

        $this->assertFalse($result->identityErased);
        $this->assertSame(0, $result->avatarReleaseQueued);
        $this->assertSame([], $bus->published);
    }

    private function useCase(
        InMemoryUserRepository $users,
        DepthRecordingTransactionManager $transactions,
        DepthObservingEventBus $bus,
    ): EraseIdentitySubject {
        return new EraseIdentitySubject(
            $users,
            new InMemoryPasswordResetTokenRepository(),
            new InMemoryRecoverySecretRepository(),
            new InMemoryTotpFactorRepository(),
            new InMemoryKeystore(),
            $transactions,
            IdentityImageAttachments::over($bus, $transactions),
            new InMemoryOwedAdministratorAlertRepository(),
        );
    }
}
