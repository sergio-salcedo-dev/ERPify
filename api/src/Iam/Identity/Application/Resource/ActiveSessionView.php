<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Application\Resource;

/**
 * The part of {@see MeResource} that is about the session and not about the person.
 */
final readonly class ActiveSessionView
{
    /**
     * @param list<MembershipResource> $memberships
     */
    public function __construct(
        public array $memberships,
        public bool $chooseOrganization,
        public string $sessionTag,
    ) {
    }
}
