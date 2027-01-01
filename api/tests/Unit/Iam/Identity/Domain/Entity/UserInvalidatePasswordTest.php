<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Iam\Identity\Domain\Entity;

use Erpify\Iam\Identity\Domain\Entity\User;
use Erpify\Iam\Identity\Domain\Enum\IdentityStatus;
use Erpify\Iam\Identity\Domain\Exception\InvalidIdentityTransition;
use Erpify\Iam\Identity\Domain\HashedPassword;
use Erpify\Tests\Unit\Iam\Identity\Domain\Entity\Mother\UserMother;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[CoversClass(User::class)]
final class UserInvalidatePasswordTest extends TestCase
{
    public function testReplacesTheCredentialOfAnActiveIdentityWithoutChangingItsStatus(): void
    {
        $user = UserMother::create();
        $newHash = HashedPassword::fromHash('new-argon2id-hash');

        $user->invalidatePassword($newHash);

        $this->assertTrue($user->passwordHash()?->equals($newHash));
        $this->assertSame(IdentityStatus::ACTIVE, $user->status());
        $this->assertTrue($user->isActive());
    }

    public function testIsActiveIsTrueOnlyForAnActiveIdentity(): void
    {
        $this->assertTrue(UserMother::create()->isActive());
        $this->assertFalse(UserMother::invited()->isActive());
    }

    public function testRecordsPasswordInvalidatedForTheAggregate(): void
    {
        $user = UserMother::create();

        $user->invalidatePassword(HashedPassword::fromHash('new-argon2id-hash'));

        $events = $user->pullDomainEvents();
        $this->assertCount(1, $events);
        $this->assertSame('erpify.iam.identity.password-invalidated', $events[0]::eventName());
        $this->assertSame($user->getId(), $events[0]->aggregateId());
    }

    #[DataProvider('provideRejectsInvalidatingThePasswordOfANonActiveIdentityCases')]
    public function testRejectsInvalidatingThePasswordOfANonActiveIdentity(User $user): void
    {
        $this->expectException(InvalidIdentityTransition::class);

        $user->invalidatePassword(HashedPassword::fromHash('new-argon2id-hash'));
    }

    /**
     * @return iterable<string, array{User}>
     */
    public static function provideRejectsInvalidatingThePasswordOfANonActiveIdentityCases(): iterable
    {
        yield 'invited' => [UserMother::invited()];
        yield 'revoked' => [UserMother::revoked()];
    }
}
