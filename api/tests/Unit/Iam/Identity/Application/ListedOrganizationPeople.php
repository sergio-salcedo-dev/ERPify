<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Iam\Identity\Application;

use DateTimeImmutable;
use Erpify\Iam\Identity\Application\OrganizationPeople;
use Erpify\Iam\Identity\Domain\Email;
use Erpify\Iam\Identity\Domain\Enum\PersonStatus;
use Erpify\Iam\Identity\Domain\Exception\UserNotFound;
use Erpify\Iam\Identity\Domain\Projection\UserRow;
use Erpify\Shared\Uuid\Domain\Uuid;
use Override;
use SensitiveParameter;

/**
 * The organization's people are the ones listed, by id or by address; an id is compared case-insensitively like the
 * `uuid` column it stands for.
 *
 * @internal
 */
final readonly class ListedOrganizationPeople implements OrganizationPeople
{
    /** @var list<string> */
    private array $listed;

    public function __construct(string ...$idsAndAddresses)
    {
        $this->listed = \array_values($idsAndAddresses);
    }

    #[Override]
    public function includesAddress(#[SensitiveParameter] Email $address): bool
    {
        return \in_array($address->toString(), $this->listed, true);
    }

    #[Override]
    public function ensureIncludes(string $userId): void
    {
        Uuid::ensure($userId);

        if (!\array_any($this->listed, static fn (string $id): bool => 0 === \strcasecmp($id, $userId))) {
            throw UserNotFound::withId($userId);
        }
    }

    #[Override]
    public function get(string $userId): UserRow
    {
        $this->ensureIncludes($userId);
        $since = new DateTimeImmutable('2026-02-03T04:05:06+00:00');

        return new UserRow($userId, 'listed@erpify.example', [], PersonStatus::ACTIVE, $since, $since, false);
    }
}
