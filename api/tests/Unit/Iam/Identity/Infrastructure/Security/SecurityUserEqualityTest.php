<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Iam\Identity\Infrastructure\Security;

use Erpify\Iam\Identity\Domain\HashedPassword;
use Erpify\Iam\Identity\Infrastructure\Security\SecurityUser;
use Erpify\Tests\Unit\Iam\Identity\Domain\Entity\Mother\UserMother;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Symfony\Component\Security\Core\User\InMemoryUser;

/**
 * The equality contract the firewall asks on every authenticated request: whether the copy of the identity
 * carried in the session still matches the one the provider just reloaded. Kept apart from the adapter's
 * accessors because it answers a different question — not "what does this identity expose to Symfony" but
 * "does this session still stand" — and because each clause it compares is a separate refusal.
 *
 * @internal
 */
#[CoversClass(SecurityUser::class)]
final class SecurityUserEqualityTest extends TestCase
{
    public function testIsEqualToAnIdentityCarryingTheSameIdentifierAndCredential(): void
    {
        $securityUser = new SecurityUser(UserMother::create());

        $this->assertTrue($securityUser->isEqualTo(new SecurityUser(UserMother::create())));
    }

    public function testIsNotEqualWhenTheCredentialDiffers(): void
    {
        $securityUser = new SecurityUser(UserMother::create(password: HashedPassword::fromHash('the-old-hash')));
        $reloaded = new SecurityUser(UserMother::create(password: HashedPassword::fromHash('the-new-hash')));

        $this->assertFalse($securityUser->isEqualTo($reloaded));
    }

    public function testIsNotEqualWhenTheReloadedIdentityIsNotInService(): void
    {
        $securityUser = new SecurityUser(UserMother::create());
        $notInService = UserMother::create();
        UserMother::putOutOfService($notInService);

        $this->assertFalse($securityUser->isEqualTo(new SecurityUser($notInService)));
    }

    public function testIsNotEqualWhenTheIdentifierDiffers(): void
    {
        // Unreachable through the firewall, which resolves the reload BY this identifier — asserted here
        // because equality is a public contract, and one that ignored the identifier would call two different
        // people the same person the moment a caller resolved the reload by anything else.
        $securityUser = new SecurityUser(UserMother::create(email: 'alice@erpify.test'));
        $another = new SecurityUser(UserMother::create(email: 'mallory@erpify.test'));

        $this->assertFalse($securityUser->isEqualTo($another));
    }

    public function testIsEqualWhenBothIdentitiesAreCredentialLess(): void
    {
        $securityUser = new SecurityUser(UserMother::invited());

        $this->assertTrue($securityUser->isEqualTo(new SecurityUser(UserMother::invited())));
    }

    /**
     * A session whose stored user holds no password of its own, which is what one written by a release that did not
     * keep it reads back as: it ends, and answers no error on every request its cookie is sent with.
     */
    public function testAStoredCopyWithoutItsPasswordIsEqualToNothing(): void
    {
        $user = UserMother::create();
        $reflection = new ReflectionClass(SecurityUser::class);
        // As `unserialize()` leaves it: no constructor, and a property the payload does not name at its default.
        $stored = $reflection->newInstanceWithoutConstructor();
        $reflection->getProperty('user')->setValue($stored, $user);

        $this->assertNull($stored->getPassword());
        $this->assertFalse($stored->isEqualTo(new SecurityUser($user)));
    }

    /**
     * The aggregate is the instance every locked read of the request refreshes, and the session keeps what it was
     * signed in with: a password replaced meanwhile is not the one it carries on.
     */
    public function testAPasswordReplacedOnTheSameAggregateIsNotTheOneThatWasSignedInWith(): void
    {
        $user = UserMother::create();
        $securityUser = new SecurityUser($user);

        $user->invalidatePassword(HashedPassword::fromHash('unknown'));

        $this->assertSame(UserMother::DEFAULT_HASH, $securityUser->getPassword());
        $this->assertFalse($securityUser->isEqualTo(new SecurityUser($user)));
    }

    public function testTheSamePasswordEncodedAgainIsTheOneItCarriesOn(): void
    {
        $securityUser = new SecurityUser(UserMother::create());

        $securityUser->reencodedAs('the-new-hash');

        $this->assertTrue($securityUser->isEqualTo(
            new SecurityUser(UserMother::create(password: HashedPassword::fromHash('the-new-hash'))),
        ));
    }

    public function testIsNotEqualToAUserOfAnotherType(): void
    {
        $securityUser = new SecurityUser(UserMother::create());

        $this->assertFalse($securityUser->isEqualTo(new InMemoryUser('alice@erpify.test', UserMother::DEFAULT_HASH)));
    }
}
