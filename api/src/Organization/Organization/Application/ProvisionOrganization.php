<?php

declare(strict_types=1);

namespace Erpify\Organization\Organization\Application;

use Erpify\Organization\Organization\Domain\Entity\Organization;
use Erpify\Organization\Organization\Domain\Exception\FirstAdministratorRequired;
use Erpify\Organization\Organization\Domain\Exception\InstallationNotIsolated;
use Erpify\Organization\Organization\Domain\Exception\OrganizationNameTaken;
use Erpify\Organization\Organization\Domain\Repository\OrganizationRepository;
use Erpify\Shared\Audit\Application\AuditLogger;
use Erpify\Shared\Audit\Domain\AuditLevel;
use Erpify\Shared\Audit\Domain\AuditResource;
use Erpify\Shared\Kernel\Domain\ValueObject\NormalizedText;
use Erpify\Shared\Persistence\Application\TransactionManager;
use Erpify\Shared\Tenancy\Application\IsolationDebts;
use Erpify\Shared\Tenancy\Application\OrganizationScope;
use Erpify\Shared\Uuid\Domain\Uuid;
use Erpify\Shared\Validation\Application\Validator;
use SensitiveParameter;

/**
 * Creates an organization with the invitation of its first administrator and the row of the trail that says so, or
 * nothing at all. The mail leaves once all of it is committed.
 *
 * Every organization after the first is refused while {@see IsolationDebts} has any to name: whoever creates it would
 * be putting a second company's rows beside the first's.
 *
 * The first one may be created with no administrator, because an installation is set up before it can send a mail;
 * `organization:administrator:create` then gives it one. Any other has nobody until its invitation is accepted.
 *
 * It holds the names, then the address, then the organization it is making, whose row nobody else can see to wait for.
 * Nobody but a provision takes the names, so holding them first closes no cycle with whoever holds the address.
 *
 * The coupling is that of one transaction that writes in three contexts, each behind its own port.
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 */
final readonly class ProvisionOrganization
{
    private const string PROVISIONED_ACTION = 'ORGANIZATION_PROVISIONED';

    private const string RESOURCE_TYPE = 'Organization';

    public function __construct(
        private OrganizationRepository $organizations,
        private IsolationDebts $isolation,
        private FirstAdministrator $firstAdministrator,
        private OrganizationScope $scope,
        private AuditLogger $auditLogger,
        private Validator $validator,
        private TransactionManager $transactions,
    ) {
    }

    /**
     * Refuses the name for whatever would refuse it whoever its administrator is, so that nobody is asked for an
     * address that would be of no use. It holds nothing afterwards, so {@see provision()} asks again.
     *
     * @throws InstallationNotIsolated when it is not the first organization and the installation is not ready
     * @throws OrganizationNameTaken   when another organization already goes by the name
     */
    public function ensureMayBeCreated(string $name): void
    {
        $organization = $this->named(Uuid::generate(), $name);

        $this->transactions->transactional(fn (): bool => $this->isTheFirst($organization));
    }

    /**
     * @throws FirstAdministratorRequired when it is not the first organization and nobody is named to administer it
     * @throws InstallationNotIsolated    when it is not the first organization and the installation is not ready
     * @throws OrganizationNameTaken      when another organization already goes by the name
     */
    public function provision(
        string $name,
        #[SensitiveParameter]
        ?string $administratorAddress = null,
    ): ProvisionedOrganization {
        $id = Uuid::generate();
        $organization = $this->named($id, $name);

        $invitation = $this->transactions->transactional(
            function () use ($id, $organization, $administratorAddress): ?FirstAdministratorInvitation {
                if (!$this->isTheFirst($organization) && null === $administratorAddress) {
                    throw new FirstAdministratorRequired();
                }

                $this->organizations->save($organization);

                $begin = function () use ($id, $administratorAddress): ?FirstAdministratorInvitation {
                    $this->auditLogger->log(
                        self::PROVISIONED_ACTION,
                        AuditLevel::SECURITY,
                        AuditResource::of(self::RESOURCE_TYPE, $id),
                    );

                    return null === $administratorAddress
                        ? null
                        : $this->firstAdministrator->invite($administratorAddress);
                };

                return $this->scope->within($id, $begin);
            },
        );

        return new ProvisionedOrganization(
            $id,
            $organization->name(),
            $invitation?->id,
            // The sender reads the invitation back before it hands it over, and only its organization can see it.
            $invitation instanceof FirstAdministratorInvitation
                && $this->scope->within($id, $invitation->send(...)),
        );
    }

    private function named(string $id, string $name): Organization
    {
        $organization = Organization::provision($id, $name);
        $this->validator->ensure($organization);

        return $organization;
    }

    /**
     * True until the transaction ends, because the names are held. One that is not the first and may not join the
     * others is refused.
     */
    private function isTheFirst(Organization $organization): bool
    {
        $this->organizations->holdNames();
        $names = $this->organizations->names();

        if ([] === $names) {
            return true;
        }

        $debts = $this->isolation->outstanding();

        if ([] !== $debts) {
            throw new InstallationNotIsolated($debts);
        }

        if (\in_array(self::comparable($organization->name()), \array_map(self::comparable(...), $names), true)) {
            throw new OrganizationNameTaken();
        }

        return false;
    }

    /**
     * Two names that read the same are one, and what cannot be seen tells nobody two organizations apart. Spaces go
     * first, because a line break is a control character too.
     */
    private static function comparable(string $name): string
    {
        $visible = \preg_replace(['/[\s\p{Z}\x{2800}]+/u', '/[\p{Cc}\p{Cf}\p{DI}]+/u'], [' ', ''], $name);

        return \trim((string) \preg_replace('/ +/', ' ', NormalizedText::normalize((string) $visible)));
    }
}
