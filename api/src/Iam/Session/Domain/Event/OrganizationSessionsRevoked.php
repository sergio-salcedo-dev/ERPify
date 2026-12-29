<?php

declare(strict_types=1);

namespace Erpify\Iam\Session\Domain\Event;

use DateTimeImmutable;
use Erpify\Shared\Event\Domain\DomainEvent;
use Override;

/**
 * Records that every session a user held in one organization was revoked, and none of another one's. The subject is the
 * user, so the aggregateId is the `userId`, and the payload says which organization. Its sibling
 * {@see AllSessionsRevoked} is the same fact about every organization at once.
 */
final class OrganizationSessionsRevoked extends DomainEvent
{
    public function __construct(
        string $aggregateId,
        private readonly string $organizationId,
        ?string $eventId = null,
        ?DateTimeImmutable $occurredOn = null,
    ) {
        parent::__construct($aggregateId, $eventId, $occurredOn);
    }

    #[Override]
    public static function eventName(): string
    {
        return 'erpify.iam.session.organization-revoked';
    }

    #[Override]
    public static function aggregateType(): string
    {
        return 'Iam.Session';
    }

    /**
     * @return array{organizationId: string}
     */
    #[Override]
    public function toPrimitives(): array
    {
        return ['organizationId' => $this->organizationId];
    }

    /**
     * @param array<string, mixed> $body
     */
    #[Override]
    public static function fromPrimitives(
        string $aggregateId,
        array $body,
        string $eventId,
        string $occurredOn,
    ): static {
        return new self(
            $aggregateId,
            self::stringMember($body, 'organizationId'),
            $eventId,
            new DateTimeImmutable($occurredOn),
        );
    }

    public function organizationId(): string
    {
        return $this->organizationId;
    }
}
