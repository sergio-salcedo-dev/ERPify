<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Application;

use Erpify\Iam\Identity\Domain\Exception\AdministrationNoLongerHeld;
use Erpify\Iam\Identity\Domain\Exception\LastActiveAdministratorProtected;
use Erpify\Iam\Identity\Domain\Repository\ActiveAdministratorDirectory;
use Erpify\Organization\Membership\Application\FindMembershipStanding;
use Erpify\Organization\Membership\Domain\MembershipStanding;
use Erpify\Shared\Audit\Application\ActorContextFactory;
use Erpify\Shared\Audit\Domain\ActorType;
use Erpify\Shared\Tenancy\Application\OrganizationScope;

/**
 * Keeps an act on a whole account from leaving any organization without an active administrator.
 *
 * An administrator acts on the account of somebody who belongs to their organization alone, so that one is the only one
 * there is. The operator acts for the installation, with no organization in context and on anybody, so each
 * organization the person administers is held and asked, and the refusal says which ones it is about.
 *
 * {@see hold()} comes first and {@see ensureSurvive()} once the person's row is held.
 */
final readonly class AdministeredOrganizations
{
    public function __construct(
        private AdministrationLock $administrationLock,
        private ActiveAdministratorDirectory $administrators,
        private FindMembershipStanding $memberships,
        private OrganizationScope $scope,
        private ActorContextFactory $actorContext,
    ) {
    }

    /**
     * @throws AdministrationNoLongerHeld when the acting person no longer administers the organization in context (403)
     *
     * @return list<string> the organizations held for the operator, which {@see ensureSurvive()} needs back
     */
    public function hold(string $userId): array
    {
        if (!$this->isTheOperator()) {
            $this->administrationLock->take();

            return [];
        }

        $held = $this->administeredBy($userId);

        // Ascending, as every caller that takes several organizations does.
        foreach ($held as $organizationId) {
            $this->scope->within($organizationId, $this->administrators->lockAdministration(...));
        }

        return $held;
    }

    /**
     * An organization the person came to administer while this waited for them was not held, so nothing read about it
     * would last: it counts as one that might be left without anybody.
     *
     * @param list<string> $held what {@see hold()} answered
     *
     * @throws LastActiveAdministratorProtected when an organization would be left with no active administrator (409)
     */
    public function ensureSurvive(string $userId, array $held): void
    {
        if (!$this->isTheOperator()) {
            if (!$this->administrators->survivesRemovalOf($userId)) {
                throw LastActiveAdministratorProtected::forUser($userId);
            }

            return;
        }

        $atRisk = \array_values(\array_filter(
            $this->administeredBy($userId),
            fn (string $organizationId): bool => !\in_array($organizationId, $held, true)
                || !$this->survives($organizationId, $userId),
        ));

        if ([] !== $atRisk) {
            throw LastActiveAdministratorProtected::in($userId, ...$atRisk);
        }
    }

    private function survives(string $organizationId, string $userId): bool
    {
        return $this->scope->within(
            $organizationId,
            fn (): bool => $this->administrators->survivesRemovalOf($userId),
        );
    }

    /**
     * @return list<string> in ascending order
     */
    private function administeredBy(string $userId): array
    {
        return \array_keys(\array_filter(
            $this->memberships->allOf($userId),
            static fn (MembershipStanding $standing): bool => $standing->administers(),
        ));
    }

    private function isTheOperator(): bool
    {
        return ActorType::SYSTEM === $this->actorContext->current()->type;
    }
}
