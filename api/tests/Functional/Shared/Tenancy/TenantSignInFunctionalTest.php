<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Shared\Tenancy;

use Doctrine\ORM\EntityManagerInterface;
use Erpify\Iam\Session\Infrastructure\Security\AdmittedTenantListener;
use Erpify\Organization\Membership\Domain\Repository\MembershipRepository;
use Erpify\Tests\Functional\ResolvesContainerServices;
use Erpify\Tests\Functional\SeedsAnOrganizationMember;
use Erpify\Tests\Functional\Shared\Tenancy\Fixtures\RequestPhaseTenantProbe;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The request that signs a member in, through the real firewall: whether it already acts for the member's
 * organization depends on the order of three listeners, which no unit test sees.
 *
 * @internal
 */
#[CoversClass(AdmittedTenantListener::class)]
final class TenantSignInFunctionalTest extends WebTestCase
{
    use ResolvesContainerServices;
    use SeedsAnOrganizationMember;

    private const string MEMBER = '019877c2-5d6e-7fc0-8163-5e6f7a8b9cad';

    private const string EMAIL = 'tenant-sign-in@erpify.test';

    private const string PASSWORD = 'the-password-of-the-member';

    private KernelBrowser $client;

    private RequestPhaseTenantProbe $probe;

    #[Override]
    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
        $this->probe = $this->service(RequestPhaseTenantProbe::class);
        $this->seedAnOrganizationMember(self::MEMBER, self::EMAIL, self::PASSWORD);
    }

    protected function tearDown(): void
    {
        $this->service(EntityManagerInterface::class)->getConnection()->executeStatement(
            'DELETE FROM iam_session WHERE user_id = CAST(:id AS uuid)',
            ['id' => self::MEMBER],
        );
        $this->forgetTheOrganizationMember(self::MEMBER, self::EMAIL);
        parent::tearDown();
    }

    #[Test]
    public function aSuccessfulSignInActsForTheMembersOrganization(): void
    {
        $organizationId = \array_key_first(
            $this->service(MembershipRepository::class)->standingsOf(self::MEMBER),
        );
        $this->assertNotNull($organizationId);

        $this->signIn(self::PASSWORD);

        $this->assertResponseIsSuccessful();
        $this->assertSame([$organizationId], $this->probe->atController);
    }

    #[Test]
    public function aFailedOneActsForNone(): void
    {
        $this->signIn('not-the-password-of-the-member');

        $this->assertResponseStatusCodeSame(401);
        $this->assertSame([null], $this->probe->atTerminate);
    }

    private function signIn(string $password): void
    {
        $this->client->request(
            'POST',
            '/api/v1/backoffice/login',
            server: [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_ACCEPT' => 'application/json',
                'HTTP_ORIGIN' => 'http://localhost',
            ],
            content: (string) \json_encode(['email' => self::EMAIL, 'password' => $password]),
        );
    }
}
