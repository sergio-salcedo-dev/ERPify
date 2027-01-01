<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Organization;

use Erpify\Organization\Organization\Application\FirstAdministrator;
use Erpify\Organization\Organization\Application\ProvisionOrganization;
use Erpify\Organization\Organization\Domain\Repository\OrganizationRepository;
use Erpify\Shared\Audit\Application\AuditLogger;
use Erpify\Shared\Persistence\Application\TransactionManager;
use Erpify\Shared\Tenancy\Application\IsolationDebts;
use Erpify\Shared\Tenancy\Application\OrganizationScope;
use Erpify\Shared\Validation\Application\Validator;
use Psr\Container\ContainerInterface;
use RuntimeException;

/**
 * The provisioning use case as the container builds it, except for the collaborators a test puts in their place.
 *
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects") it builds a use case that writes in three contexts
 */
final class ProvisioningWith
{
    public static function replaced(
        ContainerInterface $services,
        ?AuditLogger $auditLogger = null,
        ?FirstAdministrator $firstAdministrator = null,
        ?IsolationDebts $debts = null,
    ): ProvisionOrganization {
        return new ProvisionOrganization(
            self::service($services, OrganizationRepository::class),
            $debts ?? self::service($services, IsolationDebts::class),
            $firstAdministrator ?? self::service($services, FirstAdministrator::class),
            self::service($services, OrganizationScope::class),
            $auditLogger ?? self::service($services, AuditLogger::class),
            self::service($services, Validator::class),
            self::service($services, TransactionManager::class),
        );
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $id
     *
     * @return T
     */
    private static function service(ContainerInterface $services, string $id): object
    {
        $service = $services->get($id);

        return $service instanceof $id ? $service : throw new RuntimeException($id . ' is not a service.');
    }
}
