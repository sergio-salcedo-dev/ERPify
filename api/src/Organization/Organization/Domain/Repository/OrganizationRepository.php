<?php

declare(strict_types=1);

namespace Erpify\Organization\Organization\Domain\Repository;

use Erpify\Organization\Organization\Domain\Entity\Organization;
use LogicException;

/**
 * Aggregate-lifecycle port for {@see Organization}.
 *
 * {@see OrganizationRepository::findTheOne()} materializes the "one organization per installation"
 * assumption: it returns the single provisioned organization (or null before bootstrap). The provisioning
 * use case reads it to reject a second organization; the membership use case reads it to resolve the
 * organization a new member belongs to. Both stay honest the day tenancy opens — the method becomes a
 * lookup by tenant rather than a singleton, without touching its callers' shape.
 */
interface OrganizationRepository
{
    public function save(Organization $organization): void;

    public function findById(string $id): ?Organization;

    public function findTheOne(): ?Organization;

    /**
     * How many organizations the installation holds, for a caller that may assume the only one but must not
     * pick among several.
     */
    public function count(): int;

    /**
     * Holds the organization until the transaction ends, against whoever holds it the same way. Rows that reference the
     * organization can still be written meanwhile.
     *
     * @throws LogicException when no transaction is open: the hold would be over before the caller could rely on it; or
     *                        when the unit of work sees no such organization, so nothing would be held
     */
    public function hold(string $id): void;
}
