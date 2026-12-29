<?php

declare(strict_types=1);

namespace Erpify\Organization\Membership\Domain\Event;

use DateTimeImmutable;
use Erpify\Shared\Event\Domain\OrganizationDomainEvent;
use Override;

/**
 * A fact about one person in one organization. The aggregate id is the membership's, which says nothing once the row is
 * gone, so the payload names the person; their erasure rewrites that id wherever the log holds it.
 */
abstract class MembershipEvent extends OrganizationDomainEvent
{
    final public function __construct(
        string $aggregateId,
        private readonly string $userId,
        ?string $eventId = null,
        ?DateTimeImmutable $occurredOn = null,
    ) {
        parent::__construct($aggregateId, $eventId, $occurredOn);
    }

    #[Override]
    final public static function aggregateType(): string
    {
        return 'Organization.Membership';
    }

    /**
     * @return array{userId: string}
     */
    #[Override]
    final public function toPrimitives(): array
    {
        return ['userId' => $this->userId];
    }

    /**
     * @param array<string, mixed> $body
     */
    #[Override]
    final public static function fromPrimitives(
        string $aggregateId,
        array $body,
        string $eventId,
        string $occurredOn,
    ): static {
        return new static(
            $aggregateId,
            self::stringMember($body, 'userId'),
            $eventId,
            new DateTimeImmutable($occurredOn),
        );
    }
}
