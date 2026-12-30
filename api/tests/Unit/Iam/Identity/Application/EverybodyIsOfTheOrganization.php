<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Iam\Identity\Application;

use Erpify\Iam\Identity\Application\OrganizationPeople;
use Erpify\Iam\Identity\Domain\Email;
use Erpify\Iam\Identity\Domain\Projection\UserRow;
use Override;
use SensitiveParameter;

/**
 * Whoever is asked for by id is one of the organization's people, and no address is, for a test that is about something
 * else.
 *
 * @internal
 */
final readonly class EverybodyIsOfTheOrganization implements OrganizationPeople
{
    #[Override]
    public function ensureIncludes(string $userId): void
    {
        $this->listing($userId)->ensureIncludes($userId);
    }

    #[Override]
    public function get(string $userId): UserRow
    {
        return $this->listing($userId)->get($userId);
    }

    #[Override]
    public function includesAddress(#[SensitiveParameter] Email $address): bool
    {
        return false;
    }

    private function listing(string $userId): ListedOrganizationPeople
    {
        return new ListedOrganizationPeople($userId);
    }
}
