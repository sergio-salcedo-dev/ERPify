<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Iam\Identity\Application;

use DateTimeImmutable;
use Erpify\Iam\Identity\Application\OrganizationPeople;
use Erpify\Iam\Identity\Domain\Enum\PersonStatus;
use Erpify\Iam\Identity\Domain\Exception\UserNotFound;
use Erpify\Iam\Identity\Domain\Projection\UserRow;
use Erpify\Shared\Uuid\Domain\Uuid;
use Override;

/**
 * The organization's people are the ones listed, compared case-insensitively like the `uuid` columns they stand for.
 *
 * @internal
 */
final readonly class ListedOrganizationPeople implements OrganizationPeople
{
    /** @var list<string> */
    private array $userIds;

    public function __construct(string ...$userIds)
    {
        $this->userIds = \array_values($userIds);
    }

    #[Override]
    public function ensureIncludes(string $userId): void
    {
        Uuid::ensure($userId);

        if (!\array_any($this->userIds, static fn (string $id): bool => 0 === \strcasecmp($id, $userId))) {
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
