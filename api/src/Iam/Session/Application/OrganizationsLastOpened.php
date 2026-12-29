<?php

declare(strict_types=1);

namespace Erpify\Iam\Session\Application;

use Erpify\Iam\Session\Domain\Exception\SessionStoreUnavailable;
use Erpify\Iam\Session\Domain\Repository\OrganizationSessions;
use Erpify\Shared\Uuid\Domain\InvalidUuidException;
use Erpify\Shared\Uuid\Domain\Uuid;

/**
 * Published read use case for where a person opened a session, the latest first, of those they chose or
 * that needed no choosing. It is about the person themselves, who
 * has just proven who they are, and says nothing of whether they may still work there.
 */
final readonly class OrganizationsLastOpened
{
    public function __construct(private OrganizationSessions $sessions)
    {
    }

    /**
     * @throws InvalidUuidException    when the id is not a well-formed UUID
     * @throws SessionStoreUnavailable when the store is unreachable
     *
     * @return list<string>
     */
    public function by(string $userId): array
    {
        Uuid::ensure($userId);

        return $this->sessions->lastOpenedBy($userId);
    }
}
