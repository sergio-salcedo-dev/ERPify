<?php

declare(strict_types=1);

namespace Erpify\Shared\Event\Domain;

use Erpify\Shared\Uuid\Domain\Uuid;
use LogicException;

/**
 * An event about a row that belongs to one organization, which it names.
 *
 * The organization is part of the envelope, like the aggregate's id: it is stored in the row's own column and never
 * in the payload. The aggregate that records the event states it from the organization it holds, so whoever consumes
 * the event, in a worker or from the log, reads the row's owner and never the organization of whoever is asking.
 *
 * @SuppressWarnings("PHPMD.NumberOfChildren")
 */
abstract class OrganizationDomainEvent extends DomainEvent
{
    private ?string $organizationId = null;

    final public function ofOrganization(string $organizationId): static
    {
        Uuid::ensure($organizationId);

        $event = clone $this;
        $event->organizationId = $organizationId;

        return $event;
    }

    final public function namesAnOrganization(): bool
    {
        return null !== $this->organizationId;
    }

    /**
     * @throws LogicException when nobody stated it, which is a defect of whoever recorded the event
     */
    final public function organizationId(): string
    {
        return $this->organizationId
            ?? throw new LogicException(\sprintf('"%s" names no organization.', static::eventName()));
    }
}
