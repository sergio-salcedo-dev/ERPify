<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Application;

/**
 * The organization a sign-in opens, and whether the person should be asked if that is where they meant to work.
 */
final readonly class SignInOrganization
{
    public function __construct(public string $id, public bool $isAGuess)
    {
    }
}
