<?php

declare(strict_types=1);

namespace Erpify\Tests\Double\Realtime;

use Override;
use Symfony\Component\Security\Core\Authorization\AccessDecision;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

/** A caller who holds these permissions and no other. */
final readonly class GrantedPermissions implements AuthorizationCheckerInterface
{
    /** @param list<string> $granted */
    public function __construct(private array $granted)
    {
    }

    /** @SuppressWarnings("PHPMD.UnusedFormalParameter") */
    #[Override]
    public function isGranted(mixed $attribute, mixed $subject = null, ?AccessDecision $accessDecision = null): bool
    {
        return \in_array($attribute, $this->granted, true);
    }
}
