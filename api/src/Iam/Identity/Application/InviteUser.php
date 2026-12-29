<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Application;

use Erpify\Iam\Identity\Domain\Email;
use Erpify\Iam\Identity\Domain\Entity\User;
use Erpify\Iam\Identity\Domain\Repository\UserRepository;
use Erpify\Shared\Access\Domain\Role;
use Erpify\Shared\Uuid\Domain\Uuid;
use Erpify\Shared\Validation\Application\Validator;
use SensitiveParameter;

/**
 * Provisions an `INVITED` identity with no credential yet — the invitation onboarding path, the credential-less
 * sibling of {@see CreateUser}. The server mints the id (UUID v7), the aggregate enforces its invariants
 * (canonical email) and {@see Validator::ensure()} runs the entity constraints (`#[Assert\Email]`
 * and the `#[UniqueEntity(email)]` guard) before persisting, so a duplicate email surfaces as a clean validation
 * failure rather than a raw DB error. That check is a SELECT and the write is an INSERT, so a request that
 * commits the same address in between still reaches the unique index; the port translates that into a conflict
 * carrying no address, rather than letting the driver's message — which names one — become the answer. The
 * owner sets the password later by accepting the invitation.
 *
 * This is the published seam the invitation orchestrator funnels through, so it never touches the {@see User}
 * aggregate factory across the context boundary — the same shape the bootstrap uses via {@see CreateUser}.
 *
 * The roles are held by the membership, which the orchestrator grants in the same transaction; they are named here to
 * be recorded. Being that single seam is why the roles an invitation carries are recorded here rather than at the HTTP
 * edge: both the console endpoint and the `iam:invitation:create` CLI reach an identity's first role set through
 * this method, so one call covers both and the CLI is attributed as `system` instead of leaving no trace at all.
 * Without it an administrator wanting a second administrator off the record would simply invite one rather than
 * promote one, and `audit_log` would hold nothing — the permission names the act on both paths, so the record
 * has to as well.
 */
final readonly class InviteUser
{
    public function __construct(
        private UserRepository $users,
        private Validator $validator,
        private RecordGrantedRoles $grantedRoles,
        private IdentityAddressLock $addressLock,
    ) {
    }

    /**
     * The identity that already has the address, or none, true until the surrounding transaction ends: the address is
     * held first, so nobody is invited to it in between, and then the identity's row, so nobody erases the person in
     * between. An erasure that got there first is waited for, and leaves the address nobody's. A value that is no
     * address belongs to nobody, and {@see invite()} says so.
     */
    public function whoeverHas(#[SensitiveParameter] string $email): ?User
    {
        $address = Email::tryFrom($email);

        if (!$address instanceof Email) {
            return null;
        }

        $this->addressLock->hold($address);

        return $this->users->findByEmailForUpdate($address);
    }

    public function invite(#[SensitiveParameter] string $email, Role ...$roles): User
    {
        $user = User::invite(Uuid::generate(), $email);

        $this->validator->ensure($user);
        $this->users->save($user);

        $this->grantedRoles->record($user, ...$roles);

        return $user;
    }
}
