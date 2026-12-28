<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Shared\Tenancy;

use Erpify\Iam\Session\Infrastructure\Security\AdmittedTenantListener;
use Erpify\Shared\Tenancy\Infrastructure\ScopedTenantContext;
use Erpify\Tests\Functional\AuthenticatesFunctionalRequests;
use Erpify\Tests\Functional\ResolvesContainerServices;
use Erpify\Tests\Functional\Shared\Tenancy\Fixtures\RequestPhaseTenantProbe;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The organization of a request, observed from inside it, over several requests of ONE kernel: the client does
 * not reboot between them, so what one leaves behind the next would see.
 *
 * @internal
 */
#[CoversClass(AdmittedTenantListener::class)]
#[CoversClass(ScopedTenantContext::class)]
final class TenantRequestScopeFunctionalTest extends WebTestCase
{
    use AuthenticatesFunctionalRequests;
    use ResolvesContainerServices;

    private const string FOREIGN = '019877c2-3b4c-7dae-8f41-3c4d5e6f7a8b';

    private KernelBrowser $client;

    private RequestPhaseTenantProbe $probe;

    #[Override]
    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
        $this->probe = $this->service(RequestPhaseTenantProbe::class);
    }

    #[Test]
    public function aRequestActsForItsSessionsOrganizationAndTheNextWithoutASessionForNone(): void
    {
        $this->authenticateClient($this->client);

        $this->client->request('GET', '/api/v1/sessions');
        $this->assertResponseIsSuccessful();
        $this->assertNull($this->service(ScopedTenantContext::class)->organizationIdIfAny(), 'the request left it set');

        $this->client->getCookieJar()->clear();
        $this->client->request('GET', '/api/v1/health');
        $this->assertResponseIsSuccessful();

        $this->assertSame([self::FUNCTIONAL_ORGANIZATION_ID, null], $this->probe->atController);
        $this->assertSame(
            [self::FUNCTIONAL_ORGANIZATION_ID, null],
            $this->probe->atTerminate,
            'what is done for a request after its response still acts for its organization',
        );
    }

    #[Test]
    public function aRequestThatEndsInAnErrorClosesItToo(): void
    {
        $this->authenticateClient($this->client);

        $this->client->request('GET', '/api/v1/backoffice/banks/' . self::FOREIGN);
        $this->assertResponseStatusCodeSame(404);

        $this->assertSame([self::FUNCTIONAL_ORGANIZATION_ID], $this->probe->atController);
        $this->assertNull($this->service(ScopedTenantContext::class)->organizationIdIfAny());
    }

    /**
     * @param array<string, string> $query
     * @param array<string, string> $server
     */
    #[Test]
    #[DataProvider('provideNothingAClientSendsChoosesTheOrganizationCases')]
    public function nothingAClientSendsChoosesTheOrganization(array $query, array $server): void
    {
        $this->authenticateClient($this->client);

        $this->client->request('GET', '/api/v1/sessions', $query, [], $server);

        $this->assertSame([self::FUNCTIONAL_ORGANIZATION_ID], $this->probe->atController);
    }

    /**
     * @return iterable<string, array{array<string, string>, array<string, string>}>
     */
    public static function provideNothingAClientSendsChoosesTheOrganizationCases(): iterable
    {
        yield 'in the query' => [['organizationId' => self::FOREIGN, 'organization' => self::FOREIGN], []];
        yield 'in a header' => [[], ['HTTP_X_ORGANIZATION_ID' => self::FOREIGN, 'HTTP_X_TENANT_ID' => self::FOREIGN]];
    }
}
