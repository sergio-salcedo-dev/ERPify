<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Application;

use Erpify\Iam\Identity\Domain\Entity\User;
use Erpify\Iam\Identity\Domain\HashedPassword;
use Erpify\Iam\Identity\Domain\Repository\UserRepository;
use Erpify\Shared\Access\Domain\Role;
use Erpify\Shared\Audit\Application\AuditLogger;
use Erpify\Shared\Audit\Domain\AuditLevel;
use Erpify\Shared\Audit\Domain\AuditResource;
use Erpify\Shared\Uuid\Domain\Uuid;
use Erpify\Shared\Validation\Application\Validator;
use SensitiveParameter;

/**
 * Registers a new user: the server mints the id (UUID v7), the aggregate enforces its invariants (canonical
 * email) and {@see Validator::ensure()} runs the entity constraints — `#[Assert\Email]` and
 * the `#[UniqueEntity(email)]` uniqueness guard — before persisting, propagating its validation failure (e.g.
 * a duplicate email) to the caller. That guard is a SELECT and the write is an INSERT, so an address
 * committed in between still reaches the unique index; the port answers that with a conflict carrying no
 * address, rather than the driver's own message, which names one. The credential arrives already hashed;
 * hashing stays in Infrastructure.
 *
 * The roles are held by the membership, which the caller grants in the same transaction; they are named here to be
 * recorded. There is at least one, because an account that signs in at once is made for somebody to do something.
 */
final readonly class CreateUser
{
    private const string ROLES_GRANTED_ACTION = 'USER_ROLES_GRANTED';

    public function __construct(
        private UserRepository $users,
        private Validator $validator,
        private AuditLogger $auditLogger,
    ) {
    }

    public function create(
        #[SensitiveParameter]
        string $email,
        HashedPassword $password,
        Role $role,
        Role ...$others,
    ): User {
        $user = User::register(Uuid::generate(), $email, $password);

        $this->validator->ensure($user);
        $this->users->save($user);
        $this->recordRoles($user, $role, ...$others);

        return $user;
    }

    /** The row {@see JoinOrganization} writes for whoever accepts an invitation, so one query answers for both. */
    private function recordRoles(User $user, Role ...$roles): void
    {
        $granted = \array_values(\array_unique(\array_column($roles, 'value')));
        \sort($granted);

        $this->auditLogger->log(
            self::ROLES_GRANTED_ACTION,
            AuditLevel::SECURITY,
            AuditResource::of(FulfilIdentityErasure::SUBJECT_RESOURCE_TYPE, (string) $user->getId()),
            ['previous_roles' => [], 'new_roles' => $granted],
        );
    }
}
