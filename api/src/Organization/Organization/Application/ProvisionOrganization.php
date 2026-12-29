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
 * `organization:administrator:create` then gives it one.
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
        $organization = Organization::provision($id, $name);
        $this->validator->ensure($organization);

        $invitation = $this->transactions->transactional(
            function () use ($id, $organization, $administratorAddress): ?FirstAdministratorInvitation {
                $this->organizations->holdNames();
                $this->ensureMayJoin($this->organizations->names(), $organization, $administratorAddress);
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

    /**
     * @param list<string> $names of the organizations there are
     */
    private function ensureMayJoin(array $names, Organization $organization, ?string $administratorAddress): void
    {
        if ([] === $names) {
            return;
        }

        $debts = $this->isolation->outstanding();

        if ([] !== $debts) {
            throw new InstallationNotIsolated($debts);
        }

        if (\in_array(self::comparable($organization->name()), \array_map(self::comparable(...), $names), true)) {
            throw new OrganizationNameTaken();
        }

        if (null === $administratorAddress) {
            throw new FirstAdministratorRequired();
        }
    }

    /** Two names that read the same are one. */
    private static function comparable(string $name): string
    {
        return \trim((string) \preg_replace('/\s+/u', ' ', NormalizedText::normalize($name)));
    }
}
