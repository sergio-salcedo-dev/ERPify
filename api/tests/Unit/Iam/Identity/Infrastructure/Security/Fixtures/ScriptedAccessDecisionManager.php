<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Iam\Identity\Infrastructure\Security\Fixtures;

use Override;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\AccessDecision;
use Symfony\Component\Security\Core\Authorization\AccessDecisionManagerInterface;

/**
 * An {@see AccessDecisionManagerInterface} that answers one fixed verdict and keeps every attribute list it was asked
 * about, so a voter's delegation can be asserted both ways: what it asked and what it did with the answer.
 *
 * @internal
 */
final class ScriptedAccessDecisionManager implements AccessDecisionManagerInterface
{
    /** @var list<list<mixed>> */
    public array $asked = [];

    public function __construct(private readonly bool $grants)
    {
    }

    /**
     * @param array<mixed> $attributes
     *
     * @SuppressWarnings("PHPMD.UnusedFormalParameter") the token, the subject and the explanation are the interface's;
     * this double answers one fixed verdict whatever they are
     */
    #[Override]
    public function decide(
        TokenInterface $token,
        array $attributes,
        mixed $object = null,
        ?AccessDecision $accessDecision = null,
    ): bool {
        $this->asked[] = \array_values($attributes);

        return $this->grants;
    }
}
