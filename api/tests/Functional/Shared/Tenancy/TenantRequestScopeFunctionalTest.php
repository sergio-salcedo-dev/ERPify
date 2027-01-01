<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Shared\Tenancy;

use Doctrine\DBAL\Connection;
use Erpify\Iam\Identity\Infrastructure\Security\RecoveryBudgetKey;
use Erpify\Iam\Session\Infrastructure\Security\AdmittedTenantListener;
use Erpify\Iam\Session\Infrastructure\Security\PreIdentityRoutes;
use Erpify\Shared\Tenancy\Infrastructure\ScopedTenantContext;
use Erpify\Tests\Functional\AuthenticatesFunctionalRequests;
use Erpify\Tests\Functional\ResolvesContainerServices;
use Erpify\Tests\Functional\Shared\Tenancy\Fixtures\RequestPhaseTenantProbe;
use Erpify\Tests\Support\Database\OwnerConnection;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;

/**
 * The organization of a request, observed from inside it, over several requests of ONE kernel: the client does
 * not reboot between them, so what one leaves behind the next would see.
 *
 * @internal
 */
#[CoversClass(AdmittedTenantListener::class)]
#[CoversClass(PreIdentityRoutes::class)]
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
     * The cookie is whoever's browser this is, and the request is about whoever the body names.
     */
    #[Test]
    #[DataProvider('provideAPreIdentityRouteActsForNobodyWhateverSessionComesWithItCases')]
    public function aPreIdentityRouteActsForNobodyWhateverSessionComesWithIt(string $method, string $uri): void
    {
        $this->authenticateClient($this->client);

        $this->post($uri, [], $method);

        $this->assertSame([null], $this->probe->atController);
        $this->assertSame([null], $this->probe->atTerminate);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function provideAPreIdentityRouteActsForNobodyWhateverSessionComesWithItCases(): iterable
    {
        yield 'health' => ['GET', '/api/v1/health'];
        yield 'an invitation' => ['POST', '/api/v1/backoffice/invitations/accept'];
        yield 'a forgotten password' => ['POST', '/api/v1/backoffice/forgot-password'];
        yield 'a recovery secret' => ['POST', '/api/v1/backoffice/recovery/redeem'];
        yield 'a password reset' => ['POST', '/api/v1/backoffice/reset-password'];
    }

    /**
     * The row names the person whose address it was. In the organization of the browser's session, its readers would
     * learn that the address exists.
     */
    #[Test]
    public function aThrottledRecoveryIsNotInTheTrailOfTheSessionItCameWith(): void
    {
        $email = \sprintf('throttled-%s@erpify.test', \bin2hex(\random_bytes(6)));
        $limiter = self::getContainer()->get('limiter.password_recovery_per_email');
        $this->assertInstanceOf(RateLimiterFactoryInterface::class, $limiter);

        $secret = self::getContainer()->getParameter('kernel.secret');
        $this->assertIsString($secret);
        $key = RecoveryBudgetKey::hashed($email, $secret);

        while ($limiter->create($key)->consume()->isAccepted()) {
            // The budget of the address, spent.
        }

        $this->authenticateClient($this->client);
        $this->post('/api/v1/backoffice/forgot-password', ['email' => $email]);

        $this->assertResponseStatusCodeSame(202);
        $this->assertSame([['organization_id' => null]], OwnerConnection::beside($this->service(Connection::class))
            ->fetchAllAssociative(
                "SELECT organization_id FROM audit_log WHERE action = 'PASSWORD_RECOVERY_THROTTLED' "
                . 'AND correlation_id = CAST(? AS UUID)',
                [$this->client->getResponse()->headers->get('X-Correlation-ID')],
            ));
    }

    /**
     * @param array<string, string> $server
     */
    #[Test]
    #[DataProvider('provideNothingAClientSendsChoosesTheOrganizationCases')]
    public function nothingAClientSendsChoosesTheOrganization(
        string $method,
        string $uri,
        array $server = [],
        ?string $content = null,
    ): void {
        $this->authenticateClient($this->client);

        $this->client->request($method, $uri, [], [], $server, $content);

        $this->assertSame([self::FUNCTIONAL_ORGANIZATION_ID], $this->probe->atController);
    }

    /**
     * @return iterable<string, array{0: string, 1: string, 2?: array<string, string>, 3?: string}>
     */
    public static function provideNothingAClientSendsChoosesTheOrganizationCases(): iterable
    {
        $named = ['organizationId' => self::FOREIGN, 'organization' => self::FOREIGN];

        yield 'in the query' => ['GET', '/api/v1/sessions?' . \http_build_query($named)];
        yield 'in a header' => [
            'GET', '/api/v1/sessions', ['HTTP_X_ORGANIZATION_ID' => self::FOREIGN, 'HTTP_X_TENANT_ID' => self::FOREIGN],
        ];
        yield 'in the path' => ['GET', '/api/v1/backoffice/banks/' . self::FOREIGN];
        yield 'in the body' => [
            'POST',
            '/api/v1/backoffice/banks',
            ['CONTENT_TYPE' => 'application/json', 'HTTP_ORIGIN' => 'http://localhost'],
            (string) \json_encode($named),
        ];
    }

    /**
     * @param array<string, string> $body
     */
    private function post(string $uri, array $body, string $method = 'POST'): void
    {
        $this->client->request(
            $method,
            $uri,
            server: ['CONTENT_TYPE' => 'application/json', 'HTTP_ORIGIN' => 'http://localhost'],
            content: (string) \json_encode($body, JSON_FORCE_OBJECT),
        );
    }
}
