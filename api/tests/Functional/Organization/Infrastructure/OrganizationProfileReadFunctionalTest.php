<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Organization\Infrastructure;

use Erpify\Organization\Organization\Infrastructure\Controller\OrganizationGetController;
use Erpify\Shared\Access\Domain\Role;
use JsonException;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Response;

/**
 * `GET /organization` against real Postgres, with two organizations in the store.
 *
 * @internal
 */
#[CoversClass(OrganizationGetController::class)]
final class OrganizationProfileReadFunctionalTest extends WebTestCase
{
    use DrivesTheOrganizationReadSurface;

    private const string PROFILE = '/api/v1/organization';

    private const string AUDITOR_EMAIL = 'orgread-auditor@erpify.test';

    /**
     * @throws JsonException
     */
    public function testTheProfileIsTheCallersOrganizationAndStatesOnlyWhatTheAggregateHolds(): void
    {
        $this->signInAsAdministratorOf(self::OWN_ORGANIZATION_ID);

        $body = $this->get(self::PROFILE);

        self::assertResponseIsSuccessful();
        $data = $this->object($body, 'data');
        $this->assertSame(['id', 'name', 'createdAt', 'updatedAt'], \array_keys($data));
        $this->assertSame(self::OWN_ORGANIZATION_ID, $this->value($data, 'id'));
        $this->assertSame('Own Organization', $this->value($data, 'name'));
    }

    /**
     * @throws JsonException
     */
    public function testTheProfileFollowsTheMembershipWhenTheCallerBelongsToTheOtherOrganization(): void
    {
        $this->signInAsAdministratorOf(self::OTHER_ORGANIZATION_ID);

        $data = $this->object($this->get(self::PROFILE), 'data');

        $this->assertSame(self::OTHER_ORGANIZATION_ID, $this->value($data, 'id'));
    }

    /**
     * @throws JsonException
     */
    public function testAReadTierMemberReadsTheProfile(): void
    {
        $this->authenticateClient($this->client);
        $this->admitTheCallerTo(self::FUNCTIONAL_USER_EMAIL, self::OWN_ORGANIZATION_ID);

        $data = $this->object($this->get(self::PROFILE), 'data');

        self::assertResponseIsSuccessful();
        $this->assertSame(self::OWN_ORGANIZATION_ID, $this->value($data, 'id'));
    }

    /**
     * An audit reader holds no rung of the ladder, so the tier verb never reaches it — at the route, not
     * only in the policy.
     *
     * @throws JsonException
     */
    public function testAnAuditReaderAloneIsRefusedTheProfile(): void
    {
        $this->authenticateAs($this->client, self::AUDITOR_EMAIL, [Role::AUDIT_READER->value]);
        $this->admitTheCallerTo(self::AUDITOR_EMAIL, self::OWN_ORGANIZATION_ID);

        $problem = $this->get(self::PROFILE);

        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        $this->assertSame('forbidden', $problem['type'] ?? null);
    }

    /**
     * One answer for a caller with no membership, whichever route asked.
     *
     * @throws JsonException
     */
    public function testACallerWithNoMembershipHasNoOrganizationOnEitherRoute(): void
    {
        $this->authenticateAdminClient($this->client);

        foreach ([self::PROFILE, self::MEMBERS] as $route) {
            $problem = $this->get($route);

            self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
            $this->assertSame('organization-not-found', $problem['type'] ?? null);
        }
    }
}
