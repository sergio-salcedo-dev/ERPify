<?php

declare(strict_types=1);

namespace Erpify\Organization\Membership\Domain\Event;

use DateTimeImmutable;
use Erpify\Shared\Access\Domain\Role;
use Erpify\Shared\Event\Domain\Exception\CorruptEventStoreRow;
use Erpify\Shared\Event\Domain\OrganizationDomainEvent;
use Override;

/**
 * Records that the whole role set of a person in an organization was replaced. The resulting set IS the fact, so the
 * payload carries it, and never what was granted or withdrawn: the act is an assignment, and the set before it is in
 * the event before. The person is named for the reason {@see MembershipEvent} gives.
 */
final class MembershipRolesChanged extends OrganizationDomainEvent
{
    /**
     * @param list<Role> $roles
     */
    public function __construct(
        string $aggregateId,
        private readonly string $userId,
        private readonly array $roles,
        ?string $eventId = null,
        ?DateTimeImmutable $occurredOn = null,
    ) {
        parent::__construct($aggregateId, $eventId, $occurredOn);
    }

    #[Override]
    public static function eventName(): string
    {
        return 'erpify.organization.membership.roles-changed';
    }

    #[Override]
    public static function aggregateType(): string
    {
        return 'Organization.Membership';
    }

    /**
     * @return array{userId: string, roles: list<string>}
     */
    #[Override]
    public function toPrimitives(): array
    {
        return [
            'userId' => $this->userId,
            'roles' => \array_map(static fn (Role $role): string => $role->value, $this->roles),
        ];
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
            self::stringMember($body, 'userId'),
            self::rolesFrom(self::arrayMember($body, 'roles')),
            $eventId,
            new DateTimeImmutable($occurredOn),
        );
    }

    /**
     * An unknown role is refused, not skipped: skipping it would replay a smaller set than the one assigned.
     *
     * @param array<mixed> $values
     *
     * @return list<Role>
     */
    private static function rolesFrom(array $values): array
    {
        return \array_values(\array_map(
            static fn (mixed $value): Role => \is_string($value)
                ? Role::from($value)
                : throw CorruptEventStoreRow::malformedPayloadMember(self::eventName(), 'roles', 'a list of strings'),
            $values,
        ));
    }
}
