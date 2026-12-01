<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Iam\Identity\Domain\Entity;

use DateTimeInterface;
use Erpify\Iam\Identity\Domain\Entity\User;
use Erpify\Shared\Clock\Domain\SystemClock;
use Erpify\Tests\Double\Clock\FixedClock;
use Erpify\Tests\Support\PHPUnit\FreezeSystemClockExtension;
use Erpify\Tests\Unit\Iam\Identity\Domain\Entity\Mother\UserMother;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionNamedType;

/**
 * An avatar change is a decision, not a business event: it moves `avatarImageId` and `updatedAt` and records nothing,
 * and holding the id the user already holds is a no-op that bumps nothing. The clock moves between storing and
 * changing, which is what makes an `updatedAt` that should not have moved observable.
 *
 * @internal
 */
#[CoversClass(User::class)]
final class UserAvatarTest extends TestCase
{
    private const string STORED_AT = '2026-06-14T09:30:00+00:00';

    private const string CHANGED_AT = '2026-06-15T11:00:00+00:00';

    private const string AVATAR = '0190b1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5c';

    private const string OTHER_AVATAR = '0190b1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5d';

    protected function tearDown(): void
    {
        FreezeSystemClockExtension::pin();

        parent::tearDown();
    }

    public function testANewUserHoldsNoAvatar(): void
    {
        $this->assertNull(UserMother::create()->getAvatarImageId());
    }

    public function testSettingAnAvatarHoldsItBumpsUpdatedAtAndRecordsNothing(): void
    {
        $user = $this->storedUser();

        $user->changeAvatar(self::AVATAR);

        $this->assertSame(self::AVATAR, $user->getAvatarImageId());
        $this->assertSame(self::CHANGED_AT, $user->getUpdatedAt()->format(DateTimeInterface::ATOM));
        $this->assertSame([], $user->pullDomainEvents(), 'an avatar change records no domain event');
    }

    public function testReplacingAndRemovingEachMoveTheIdAndBumpUpdatedAt(): void
    {
        $user = $this->storedUser();
        $user->changeAvatar(self::AVATAR);

        SystemClock::set(FixedClock::at('2026-06-16T08:00:00+00:00'));
        $user->changeAvatar(self::OTHER_AVATAR);
        $this->assertSame(self::OTHER_AVATAR, $user->getAvatarImageId());
        $this->assertSame('2026-06-16T08:00:00+00:00', $user->getUpdatedAt()->format(DateTimeInterface::ATOM));

        SystemClock::set(FixedClock::at('2026-06-17T08:00:00+00:00'));
        $user->changeAvatar(null);
        $this->assertNull($user->getAvatarImageId());
        $this->assertSame('2026-06-17T08:00:00+00:00', $user->getUpdatedAt()->format(DateTimeInterface::ATOM));
        $this->assertSame([], $user->pullDomainEvents());
    }

    public function testHoldingTheIdItAlreadyHoldsIsANoOpThatBumpsNothing(): void
    {
        $user = $this->storedUser();
        $user->changeAvatar(self::AVATAR);

        $stampedAt = $user->getUpdatedAt()->format(DateTimeInterface::ATOM);

        SystemClock::set(FixedClock::at('2026-06-18T08:00:00+00:00'));
        $user->changeAvatar(self::AVATAR);

        $this->assertSame(self::AVATAR, $user->getAvatarImageId());
        $this->assertSame($stampedAt, $user->getUpdatedAt()->format(DateTimeInterface::ATOM));
    }

    public function testRemovingWhenNoneIsHeldIsANoOpThatBumpsNothing(): void
    {
        $user = $this->storedUser();

        $user->changeAvatar(null);

        $this->assertNull($user->getAvatarImageId());
        $this->assertSame(self::STORED_AT, $user->getUpdatedAt()->format(DateTimeInterface::ATOM));
    }

    /**
     * An image has exactly one holder, so no way of producing a second `User` may carry the id along. None exists
     * today; this is the tripwire for the one that would: a `__clone`, or a method that hands back another instance of
     * the aggregate, must either not exist or be given a deliberate answer here.
     */
    public function testNoCloneOrDuplicatePathCopiesTheAvatarId(): void
    {
        $reflection = new ReflectionClass(User::class);

        $this->assertFalse($reflection->hasMethod('__clone'), 'a __clone would copy the avatar id');
        $this->assertTrue($reflection->isFinal());

        $factories = [];
        $fluent = [];

        foreach ($reflection->getMethods() as $method) {
            $returnType = $method->getReturnType();

            if (!$returnType instanceof ReflectionNamedType || !$method->isPublic()) {
                continue;
            }

            if (!\in_array($returnType->getName(), ['self', 'static', User::class], true)) {
                continue;
            }

            if ($method->isStatic()) {
                $factories[] = $method->getName();

                continue;
            }

            $fluent[] = $method->getName();
        }

        \sort($factories);

        $this->assertSame(
            ['invite', 'register'],
            $factories,
            'a new factory owes a case here: it must not copy the avatar id',
        );
        $this->assertNull(UserMother::create()->getAvatarImageId());
        $this->assertNull(UserMother::invited()->getAvatarImageId());

        // An instance method returning the aggregate must hand back itself, never a second holder of the id.
        $this->assertSame(['setId'], $fluent, 'a new instance-returning method owes a case here');

        $user = UserMother::create();
        $user->changeAvatar(self::AVATAR);

        $this->assertSame($user, $user->setId(UserMother::DEFAULT_ID));
    }

    private function storedUser(): User
    {
        SystemClock::set(FixedClock::at(self::STORED_AT));

        $user = UserMother::create();
        $user->pullDomainEvents();

        SystemClock::set(FixedClock::at(self::CHANGED_AT));

        return $user;
    }
}
