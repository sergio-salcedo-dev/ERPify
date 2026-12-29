<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Domain\Exception;

use Erpify\Shared\ErrorContract\Domain\Exception\Conflict;
use Erpify\Shared\ErrorContract\Domain\Exception\DomainException;

/**
 * Raised when taking an identity out of the active-administrator set would leave the organization with zero
 * active `ADMIN`s — the last active administrator can be neither suspended, deactivated nor erased.
 *
 * A {@see Conflict} (409): the request is well-formed and authorized but collides with a state invariant,
 * like `BankInUseException`. Distinct from {@see AccountSuspended} (403, the post-identity wall): this is
 * the guard on the write, not the response to a walled identity.
 *
 * Erasure does not raise it. An identity carrying `ADMIN` is refused earlier and more specifically by
 * {@see AdministratorErasureRequiresDemotion}, and the last active administrator necessarily carries the role,
 * so this invariant is reached only through the transitions that can shrink the set — the demotion the erasure
 * refusal sends the caller to, and the status change.
 */
final class LastActiveAdministratorProtected extends DomainException implements Conflict
{
    /** @var list<string> for the operator, who acts for every one; an administrator is never told of another */
    private array $organizationIds = [];

    public static function forUser(string $userId): self
    {
        return new self(
            type: 'last-active-administrator-protected',
            title: 'The organization cannot be left without its last active administrator.',
            context: ['userId' => $userId],
        );
    }

    public static function in(string $userId, string ...$organizationIds): self
    {
        $refusal = self::forUser($userId);
        $refusal->organizationIds = \array_values($organizationIds);

        return $refusal;
    }

    /**
     * Which organizations it is about. It stays out of the problem's context, so no response carries it.
     *
     * @return list<string>
     */
    public function organizationIds(): array
    {
        return $this->organizationIds;
    }
}
