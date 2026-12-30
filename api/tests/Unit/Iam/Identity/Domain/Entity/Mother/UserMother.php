<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Iam\Identity\Domain\Entity\Mother;

use Erpify\Iam\Identity\Domain\Entity\User;
use Erpify\Iam\Identity\Domain\Enum\IdentityStatus;
use Erpify\Iam\Identity\Domain\HashedPassword;
use ReflectionProperty;

final class UserMother
{
    public const string DEFAULT_ID = '0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5b';

    public const string DEFAULT_EMAIL = 'alice@erpify.test';

    /**
     * An opaque, obviously-fake stand-in for a precomputed hash: the domain never inspects its format,
     * only that it is non-empty. Real hashing lives in Infrastructure, never in the domain.
     */
    public const string DEFAULT_HASH = 'hashed-password-placeholder';

    /**
     * An already-credentialed, `ACTIVE` identity.
     */
    public static function create(
        string $id = self::DEFAULT_ID,
        string $email = self::DEFAULT_EMAIL,
        ?HashedPassword $password = null,
    ): User {
        return User::register(
            $id,
            $email,
            $password ?? HashedPassword::fromHash(self::DEFAULT_HASH),
        );
    }

    /**
     * An `INVITED` identity with no credential set yet: the state an invitation left somebody in when it created an
     * identity. Nothing creates one any more and a deployment may hold them, so it is built past the aggregate.
     */
    public static function invited(
        string $id = self::DEFAULT_ID,
        string $email = self::DEFAULT_EMAIL,
    ): User {
        return self::withoutCredential($id, $email, IdentityStatus::INVITED);
    }

    /**
     * An identity whose invitation was withdrawn before it was accepted, credential-less too and built the same way.
     */
    public static function revoked(string $id = self::DEFAULT_ID, string $email = self::DEFAULT_EMAIL): User
    {
        return self::withoutCredential($id, $email, IdentityStatus::REVOKED);
    }

    /**
     * What no transition does to an identity that was `ACTIVE`: for the guards that ask again whether it still is.
     */
    public static function putOutOfService(User $user): void
    {
        (new ReflectionProperty(User::class, 'status'))->setValue($user, IdentityStatus::REVOKED);
    }

    private static function withoutCredential(string $id, string $email, IdentityStatus $status): User
    {
        $user = self::create($id, $email);

        (new ReflectionProperty(User::class, 'passwordHash'))->setValue($user, null);
        (new ReflectionProperty(User::class, 'status'))->setValue($user, $status);

        return $user;
    }
}
