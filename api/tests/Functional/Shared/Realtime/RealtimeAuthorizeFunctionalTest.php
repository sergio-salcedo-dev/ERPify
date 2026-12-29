<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Shared\Realtime;

use Erpify\Backoffice\Bank\Infrastructure\Controller\BankRealtimeAuthorizeController;
use Erpify\Backoffice\Bank\Infrastructure\Realtime\BankRealtimeFeed;
use Erpify\Backoffice\BankAccount\Infrastructure\Controller\BankAccountRealtimeAuthorizeController;
use Erpify\Backoffice\BankAccount\Infrastructure\Realtime\BankAccountRealtimeFeed;
use Erpify\Tests\Double\Tenancy\FixedTenantContext;
use Erpify\Tests\Functional\AuthenticatesFunctionalRequests;
use Erpify\Tests\Support\MercureClaims;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\BrowserKit\Cookie;
use Symfony\Component\HttpFoundation\Request;

/**
 * What the two authorize routes tell the client and put in the one cookie a browser has for the hub.
 *
 * @internal
 */
#[CoversClass(BankRealtimeAuthorizeController::class)]
#[CoversClass(BankAccountRealtimeAuthorizeController::class)]
#[CoversClass(BankRealtimeFeed::class)]
#[CoversClass(BankAccountRealtimeFeed::class)]
final class RealtimeAuthorizeFunctionalTest extends WebTestCase
{
    use AuthenticatesFunctionalRequests;

    private const string PREFIX = 'urn:erpify:org:' . FixedTenantContext::ORGANIZATION_ID . ':backoffice:';

    private const array OF_BANKS = [
        'collection' => self::PREFIX . 'banks',
        'detail' => self::PREFIX . 'bank:{id}',
    ];

    private const array OF_ACCOUNTS = [
        'collection' => self::PREFIX . 'bankaccounts',
        'bankCollection' => self::PREFIX . 'bank:{bankId}:accounts',
        'detail' => self::PREFIX . 'bankaccount:{id}',
    ];

    /**
     * A browser drops a longer cookie without a word, and every stream then opens with none. The cookie grows with
     * each topic of each feed.
     */
    private const int BYTES_A_BROWSER_KEEPS = 4096;

    private KernelBrowser $client;

    #[Override]
    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->authenticateClient($this->client);
    }

    #[Test]
    public function eachRouteTellsItsTopicsInTheOrganizationOfTheSession(): void
    {
        $this->assertSame(self::OF_BANKS, $this->authorize('banks'));
        $this->assertSame(self::OF_ACCOUNTS, $this->authorize('bank-accounts'));
    }

    /** The second one asked replaces the cookie of the first, whose stream shows it again when it reconnects. */
    #[Test]
    public function whicheverIsAskedLastTheCookieServesTheStreamsOfBoth(): void
    {
        foreach (['banks', 'bank-accounts'] as $feed) {
            $this->authorize($feed);
            $cookie = $this->client->getCookieJar()->get('mercureAuthorization', '/.well-known/mercure');
            $this->assertInstanceOf(Cookie::class, $cookie, $feed);

            $this->assertLessThan(self::BYTES_A_BROWSER_KEEPS, \strlen((string) $cookie), $feed);
            $claims = MercureClaims::of($cookie->getValue());
            $this->assertEqualsCanonicalizing(
                [...\array_values(self::OF_BANKS), ...\array_values(self::OF_ACCOUNTS)],
                $claims->subscribe,
                $feed,
            );
            $this->assertSame([], $claims->publish);
        }
    }

    private function authorize(string $feed): mixed
    {
        $this->client->request(Request::METHOD_GET, \sprintf('/api/v1/backoffice/%s/realtime/authorize', $feed));
        self::assertResponseStatusCodeSame(200);
        $answer = \json_decode((string) $this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);

        return \is_array($answer) ? $answer['data'] ?? null : null;
    }
}
