<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Iam\Invitation;

use Doctrine\DBAL\Connection;
use Erpify\Iam\Identity\Domain\Email;
use Erpify\Iam\Identity\Domain\Entity\User;
use Erpify\Iam\Identity\Domain\Repository\UserRepository;
use Erpify\Iam\Identity\Infrastructure\Security\SessionTagHeader;
use Erpify\Iam\Invitation\Application\AcceptInvitation;
use Erpify\Iam\Invitation\Application\SendInvitation;
use Erpify\Iam\Invitation\Infrastructure\Http\AcceptInvitationController;
use Erpify\Shared\Access\Domain\Role;
use Erpify\Shared\Tenancy\Infrastructure\ScopedTenantContext;
use Erpify\Tests\Double\Tenancy\FixedTenantContext;
use Erpify\Tests\Functional\AuthenticatesFunctionalRequests;
use Erpify\Tests\Functional\ResolvesContainerServices;
use Erpify\Tests\Support\Database\OwnerConnection;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Response;

/**
 * An invitation of one organization, accepted from a browser signed in to another: the organization is the
 * invitation's, whoever the cookie names.
 *
 * @internal
 */
#[CoversClass(AcceptInvitation::class)]
#[CoversClass(AcceptInvitationController::class)]
final class AcceptUnderAnotherSessionFunctionalTest extends WebTestCase
{
    use AuthenticatesFunctionalRequests;
    use ResolvesContainerServices;

    private const string SESSION_OF = FixedTenantContext::ORGANIZATION_ID;

    private const string INVITED_BY = FixedTenantContext::OTHER_ORGANIZATION_ID;

    private const string INVITEE = 'invited-elsewhere@erpify.test';

    private KernelBrowser $client;

    private Connection $owner;

    #[Override]
    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
        $this->owner = OwnerConnection::beside($this->service(Connection::class));
        $this->empty();
    }

    protected function tearDown(): void
    {
        $this->empty();
        parent::tearDown();
    }

    #[Test]
    public function everythingTheAcceptanceWritesIsOfTheOrganizationThatInvited(): void
    {
        $this->enterOrganization(self::INVITED_BY);
        $token = $this->service(SendInvitation::class)->invite(self::INVITEE, Role::VIEWER)->acceptToken;
        $this->service(ScopedTenantContext::class)->reset();
        $this->authenticateClient($this->client);

        $lastEvent = $this->owner->fetchOne('SELECT MAX(sequence) FROM event_store');

        $this->accept($token);

        $response = $this->client->getResponse();
        $this->assertSame(Response::HTTP_NO_CONTENT, $response->getStatusCode(), (string) $response->getContent());
        $this->assertTrue($response->headers->has(SessionTagHeader::NAME), 'the page goes on with its old tag');
        $invitee = $this->service(UserRepository::class)->findByEmail(Email::from(self::INVITEE));
        $this->assertInstanceOf(User::class, $invitee);

        $namedIn = ['iam_session' => 'user_id', 'iam_invitation' => 'invited_user_id', 'membership' => 'user_id'];

        foreach ($namedIn as $table => $person) {
            $this->assertSame(
                [self::INVITED_BY],
                $this->owner->fetchFirstColumn(
                    \sprintf('SELECT organization_id FROM %s WHERE %s = ?', $table, $person),
                    [$invitee->getId()],
                ),
                $table,
            );
        }

        $this->assertSame(
            [['ACCEPTED', self::INVITED_BY]],
            $this->owner->fetchAllNumeric('SELECT status, organization_id FROM iam_invitation'),
        );
        // An event about a person names no organization; every other one of this acceptance names the inviting one.
        $this->assertSame(
            [self::INVITED_BY],
            $this->owner->fetchFirstColumn(
                'SELECT DISTINCT tenant_id FROM event_store WHERE sequence > ? AND tenant_id IS NOT NULL',
                [$lastEvent],
            ),
        );
        // The browser holds one session, so the one it brought ends, and goes on being a row of its own organization.
        $this->assertSame('REVOKED', $this->statusOfTheSeatedSession());
        $this->assertSame(
            [self::SESSION_OF],
            $this->owner->fetchFirstColumn(
                'SELECT organization_id FROM iam_session WHERE user_id <> ?',
                [$invitee->getId()],
            ),
        );
        // The cookie the browser was left with is theirs.
        $this->client->request(\Symfony\Component\HttpFoundation\Request::METHOD_GET, '/api/v1/me');
        self::assertResponseIsSuccessful();
        $this->assertStringContainsString(self::INVITEE, (string) $this->client->getResponse()->getContent());
    }

    private function accept(string $token): void
    {
        $this->client->request(
            \Symfony\Component\HttpFoundation\Request::METHOD_POST,
            '/api/v1/backoffice/invitations/accept',
            server: [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_ORIGIN' => 'http://localhost',
                'HTTP_X_CSRF_TOKEN' => 'a-32-char-stateless-csrf-nonce!!',
                'HTTP_X_SESSION_TAG' => 'of the page of whoever is signed in',
            ],
            content: (string) \json_encode(['token' => $token, 'password' => 'a-valid-password']),
        );
    }

    private function empty(): void
    {
        $this->owner->executeStatement(
            'TRUNCATE iam_invitation, iam_session, membership, organization, identity_user, event_store, audit_log '
            . 'CASCADE',
        );
    }
}
