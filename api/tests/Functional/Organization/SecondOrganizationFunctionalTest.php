<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Organization;

use Erpify\Iam\Invitation\Infrastructure\InvitedFirstAdministrator;
use Erpify\Organization\Organization\Application\ProvisionOrganization;
use Erpify\Shared\Tenancy\Infrastructure\ScopedTenantContext;
use Erpify\Tests\Doctrine\TestDebugDataHolder;
use Erpify\Tests\Functional\Gate\TenantIsolation\TenantRows;
use Erpify\Tests\Functional\Gate\TenantIsolation\TwoOrganizations;
use Erpify\Tests\Functional\ResolvesContainerServices;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Mime\Email;

/**
 * A further organization in an installation that already holds two with rows of everything: its first administrator
 * comes in by the mail, signs in to an organization with nothing in it but themselves, and leaves the others as they
 * were.
 *
 * @internal
 */
#[CoversClass(ProvisionOrganization::class)]
#[CoversClass(InvitedFirstAdministrator::class)]
final class SecondOrganizationFunctionalTest extends WebTestCase
{
    use ResolvesContainerServices;

    private const string ADDRESS = 'their-first-admin@erpify.test';

    private const string PASSWORD = 'a-valid-password';

    private KernelBrowser $client;

    private TenantRows $rows;

    #[Override]
    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
        $this->rows = new TenantRows(self::getContainer());
    }

    protected function tearDown(): void
    {
        $this->rows->empty();
        // It keeps every query with its trace, by static state that nothing in this lane empties.
        (new TestDebugDataHolder())->resetScenario();
        parent::tearDown();
    }

    #[Test]
    public function itsFirstAdministratorComesInToAnEmptyOrganizationAndTheOthersAreAsTheyWere(): void
    {
        $others = (new TwoOrganizations(self::getContainer(), $this->rows))->seed();
        $before = $this->rows->snapshot(...$others);

        $organization = $this->service(ProvisionOrganization::class)->provision('Third Corp', self::ADDRESS);
        $token = $this->mailedToken();
        $this->post('/api/v1/backoffice/invitations/accept', ['token' => $token, 'password' => self::PASSWORD]);
        self::assertResponseStatusCodeSame(204);

        $this->client->getCookieJar()->clear();
        $this->post('/api/v1/backoffice/login', ['email' => self::ADDRESS, 'password' => self::PASSWORD]);
        self::assertResponseIsSuccessful();

        $this->assertSame('Third Corp', $this->resource('/api/v1/organization')['name'] ?? null);
        $this->assertSame([self::ADDRESS], \array_column($this->resource('/api/v1/backoffice/users'), 'email'));

        foreach (['banks', 'bank-accounts'] as $empty) {
            $this->assertSame([], $this->resource('/api/v1/backoffice/' . $empty), $empty);
        }

        $this->assertSame([], $this->resource('/api/v1/documents'));
        $this->assertSame(0, $this->get('/api/v1/backoffice/banks/count')['total'] ?? null);
        $trail = $this->resource('/api/v1/backoffice/audit/timeline');
        $its = [
            $organization->id,
            $organization->invitationId,
            ...\array_column($this->resource('/api/v1/backoffice/users'), 'id'),
        ];
        $this->assertContains('ORGANIZATION_PROVISIONED', \array_column($trail, 'action'));

        foreach (['actorId', 'resourceId'] as $who) {
            foreach (\array_filter(\array_column($trail, $who)) as $id) {
                $this->assertContains($id, $its, $who);
            }
        }

        $this->assertSame([], \array_diff($before, $this->rows->snapshot(...$others)));
    }

    /** Whoever the host let in finds the one who was invited first, still to answer, and can send it again. */
    #[Test]
    public function theInvitationOfTheFirstAdministratorIsOneOfItsRegister(): void
    {
        $organization = $this->service(ProvisionOrganization::class)->provision('Third Corp', self::ADDRESS);
        $host = new CommandTester((new Application(self::$kernel ?? self::bootKernel()))
            ->find('organization:administrator:create'));
        $context = self::getContainer()->get(ScopedTenantContext::class);
        $this->assertInstanceOf(ScopedTenantContext::class, $context);
        $context->enter($organization->id);
        $host->execute(['email' => 'from-the-host@erpify.test', 'password' => self::PASSWORD]);
        $host->assertCommandIsSuccessful();
        $context->reset();

        $this->post('/api/v1/backoffice/login', [
            'email' => 'from-the-host@erpify.test',
            'password' => self::PASSWORD,
        ]);
        self::assertResponseIsSuccessful();
        $register = \array_column($this->resource('/api/v1/backoffice/users'), null, 'email');
        $this->assertCount(2, $register);
        $pending = $register[self::ADDRESS] ?? null;
        $this->assertIsArray($pending);
        $this->assertSame('INVITED', $pending['status'] ?? null);
        $this->assertIsString($pending['id'] ?? null);

        $this->post('/api/v1/backoffice/users/' . $pending['id'] . '/invitation/resend', []);
        self::assertResponseIsSuccessful();
        self::assertEmailCount(2, message: 'the first mail and the second');
    }

    private function mailedToken(): string
    {
        self::assertEmailCount(1);
        $mail = self::getMailerMessage();
        $this->assertInstanceOf(Email::class, $mail);
        $this->assertSame(1, \preg_match('/\?token=(\S+)/', (string) $mail->getTextBody(), $found));

        return \rawurldecode($found[1]);
    }

    /**
     * @param array<string, string> $body
     */
    private function post(string $path, array $body): void
    {
        $this->client->request(
            'POST',
            $path,
            server: [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_ACCEPT' => 'application/json',
                'HTTP_ORIGIN' => 'http://localhost',
                'HTTP_X_CSRF_TOKEN' => 'a-32-char-stateless-csrf-nonce!!',
            ],
            content: \json_encode($body, JSON_THROW_ON_ERROR),
        );
    }

    /**
     * @return array<mixed>
     */
    private function get(string $path): array
    {
        $this->client->request('GET', $path, server: ['HTTP_ACCEPT' => 'application/json']);
        $content = (string) $this->client->getResponse()->getContent();
        self::assertResponseIsSuccessful($path . ' ' . $content);
        $body = \json_decode($content, true, flags: JSON_THROW_ON_ERROR);
        $this->assertIsArray($body);

        return $body;
    }

    /**
     * @return array<mixed>
     */
    private function resource(string $path): array
    {
        $data = $this->get($path)['data'] ?? null;
        $this->assertIsArray($data, $path);

        return $data;
    }
}
