<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Iam\Invitation;

use DateInterval;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Erpify\Iam\Identity\Application\Resource\SessionNotOpenedResource;
use Erpify\Iam\Identity\Domain\Entity\User;
use Erpify\Iam\Identity\Domain\Enum\IdentityStatus;
use Erpify\Iam\Identity\Domain\Repository\UserRepository;
use Erpify\Iam\Invitation\Domain\Entity\Invitation;
use Erpify\Iam\Invitation\Domain\Enum\InvitationStatus;
use Erpify\Iam\Invitation\Domain\Repository\InvitationRepository;
use Erpify\Iam\Session\Domain\Repository\SessionRepository;
use Erpify\Organization\Membership\Domain\Entity\Membership;
use Erpify\Shared\Access\Domain\Role;
use Erpify\Shared\Clock\Domain\Clock;
use Erpify\Shared\Tenancy\Infrastructure\ScopedTenantContext;
use Erpify\Shared\Token\Domain\SingleUseToken;
use Erpify\Shared\Uuid\Domain\Uuid;
use Erpify\Tests\Functional\AssertsSessionIdRotation;
use Erpify\Tests\Functional\ComparesOpaqueRefusals;
use Erpify\Tests\Functional\ResolvesContainerServices;
use Erpify\Tests\Functional\SeatsAnOrganization;
use Erpify\Tests\Support\Database\OwnerConnection;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Response;

/**
 * Drives the public accept endpoint end-to-end against REAL Postgres and the real firewall. Proves the happy
 * path creates the account, retires the invitation and mints exactly one session (Security::login fires the
 * login path once), that all six dead-token cases collapse to one uniform 400 invalid-token, and that a
 * cross-site POST is rejected 403 without mutation.
 *
 * A full-flow functional test against the real graph legitimately touches many types (three contexts'
 * aggregates + repositories, the firewall, the token) — the coupling is inherent, not a design smell.
 *
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 */
#[CoversClass(SessionNotOpenedResource::class)]
#[CoversClass(\Erpify\Iam\Invitation\Infrastructure\Http\AcceptInvitationController::class)]
#[CoversClass(\Erpify\Iam\Invitation\Infrastructure\Http\AcceptInvitationOriginListener::class)]
#[CoversClass(\Erpify\Iam\Invitation\Infrastructure\Persistence\Doctrine\DoctrineInvitationRepository::class)]
final class InvitationAcceptFunctionalTest extends WebTestCase
{
    use AssertsSessionIdRotation;
    use ComparesOpaqueRefusals;
    use ResolvesContainerServices;
    use SeatsAnOrganization;

    private const string ACCEPT_PATH = '/api/v1/backoffice/invitations/accept';

    private const string ORIGIN = 'http://localhost';

    private const string PASSWORD = 'a-valid-password';

    private const string CSRF_TOKEN = 'a-32-char-stateless-csrf-nonce!!';

    private const string TRUNCATE_SQL
        = 'TRUNCATE iam_invitation, iam_session, membership, organization, identity_user, event_store CASCADE';

    private KernelBrowser $client;

    private Connection $connection;

    private string $organizationId;

    #[Override]
    protected function setUp(): void
    {
        $this->client = self::createClient();
        // Persistent kernel so the cached connection + container stay valid across the several requests a test
        // makes; cookies are cleared per request in post() so each accept is a clean anonymous call.
        $this->client->disableReboot();

        $entityManager = $this->service(EntityManagerInterface::class);
        $this->connection = $entityManager->getConnection();
        $this->truncate();

        $this->organizationId = $this->seatOrganization();
    }

    protected function tearDown(): void
    {
        $this->truncate();
        parent::tearDown();
    }

    public function testAcceptingCreatesTheAccountRetiresTheInvitationAndMintsExactlyOneSession(): void
    {
        [$pendingId, $token] = $this->seedSentInvitation();

        $this->post($token, self::ORIGIN);

        $this->assertStatus(Response::HTTP_NO_CONTENT);

        $this->service(EntityManagerInterface::class)->clear();
        $userId = $this->idOfTheOnlyAccount();
        $this->assertNotSame($pendingId, $userId);
        $user = $this->service(UserRepository::class)->findById($userId);
        $this->assertInstanceOf(User::class, $user);
        $this->assertSame(IdentityStatus::ACTIVE, $user->status());

        $invitation = $this->service(InvitationRepository::class)->findByIdFresh($this->onlyInvitationId());
        $this->assertInstanceOf(Invitation::class, $invitation);
        $this->assertSame(InvitationStatus::ACCEPTED, $invitation->status());

        // The login path minted the first session — exactly one, no silent double-mint.
        $this->assertCount(1, $this->service(SessionRepository::class)->findByUserId($userId));
    }

    /**
     * The state a suspension committed between the accept and the sign-in leaves behind. A trigger writes it with the
     * membership, which the acceptance creates and only the mint weighs.
     */
    public function testAPersonSuspendedMeanwhileIsToldThatNoSessionWasOpened(): void
    {
        [, $token] = $this->seedSentInvitation();
        $owner = OwnerConnection::beside($this->connection);
        $owner->executeStatement(<<<'SQL'
            CREATE FUNCTION suspended_meanwhile() RETURNS trigger LANGUAGE plpgsql AS
            $$ BEGIN NEW.status := 'SUSPENDED'; RETURN NEW; END $$
            SQL);
        $owner->executeStatement(
            'CREATE TRIGGER suspended_meanwhile BEFORE INSERT ON membership '
            . 'FOR EACH ROW EXECUTE FUNCTION suspended_meanwhile()',
        );

        try {
            $this->post($token, self::ORIGIN);
        } finally {
            $owner->executeStatement('DROP FUNCTION suspended_meanwhile CASCADE');
        }

        $this->assertStatus(Response::HTTP_OK);
        $this->assertJsonStringEqualsJsonString(
            '{"data":{"reason":"access-suspended"}}',
            (string) $this->client->getResponse()->getContent(),
        );
        $this->assertCount(
            0,
            $this->service(SessionRepository::class)->findByUserId($this->idOfTheOnlyAccount()),
        );
    }

    /**
     * Accepting signs the device in, so a session id fixed in the browser beforehand must not survive it.
     */
    public function testAcceptingSignsTheDeviceInOnASessionIdItDidNotBring(): void
    {
        [, $token] = $this->seedSentInvitation();

        $this->client->getCookieJar()->clear();
        $planted = $this->plantSessionId($this->client);
        $this->send($token, self::ORIGIN);

        $this->assertStatus(Response::HTTP_NO_CONTENT);
        $this->assertSessionIdRotatedAwayFrom($this->client, $planted);
    }

    public function testAllSixDeadTokenCasesReturnOneUniformInvalidToken(): void
    {
        $answers = [];
        $perOccurrence = [];

        $deadTokens = $this->deadTokens();

        // Distinct tokens, asserted rather than counted: two cases collapsing onto the same token would leave
        // six answers agreeing trivially while five causes are exercised, and nothing would go red — neither
        // the count nor the per-occurrence members, which vary per occurrence rather than per cause.
        $this->assertCount(6, $deadTokens);
        $this->assertCount(6, \array_unique($deadTokens));

        foreach ($deadTokens as $case => $deadToken) {
            $this->post($deadToken, self::ORIGIN);

            $response = $this->client->getResponse();
            $raw = (string) $response->getContent();

            $this->assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode(), $case . ': ' . $raw);

            [$body, $members] = $this->comparableRefusal($raw, $case);
            $perOccurrence[] = $members;

            // The six are raised from four different lines of the use case, so anything that carried that
            // provenance onto the wire — an extension, a differing `detail`, a reordered payload — diverges.
            $answers[$case] = [
                'content-type' => $response->headers->get('Content-Type'),
                'body' => $body,
            ];
        }

        // Every cause answered, asserted before the comparison: a short map would let the identity assertions
        // below compare a value against itself.
        $this->assertSame(\array_keys($deadTokens), \array_keys($answers));

        $this->assertArrayHasKey('no separator', $answers);

        $reference = $answers['no separator'];

        $this->assertArrayHasKey('type', $reference['body']);
        $this->assertSame('invalid-token', $reference['body']['type']);
        $this->assertStringContainsString('application/problem+json', (string) $reference['content-type']);

        $this->assertRefusalsAreIndistinguishable($answers, $perOccurrence);
    }

    public function testACrossSitePostIsRejectedWithoutMutating(): void
    {
        [$userId, $token] = $this->seedSentInvitation();

        $this->post($token, 'https://evil.example');

        $this->assertStatus(Response::HTTP_FORBIDDEN);

        $this->service(EntityManagerInterface::class)->clear();
        $this->assertNotInstanceOf(User::class, $this->service(UserRepository::class)->findById($userId));
        $this->assertSame([], $this->service(SessionRepository::class)->findByUserId($userId));
    }

    private function post(string $token, string $origin): void
    {
        $this->client->getCookieJar()->clear();
        $this->send($token, $origin);
    }

    private function send(string $token, string $origin): void
    {
        $this->client->request(
            \Symfony\Component\HttpFoundation\Request::METHOD_POST,
            self::ACCEPT_PATH,
            server: [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_ORIGIN' => $origin,
                'HTTP_X_CSRF_TOKEN' => self::CSRF_TOKEN,
            ],
            content: (string) \json_encode([
                'token' => $token,
                'password' => self::PASSWORD,
            ]),
        );
    }

    private function assertStatus(int $expected): void
    {
        $response = $this->client->getResponse();
        $this->assertSame($expected, $response->getStatusCode(), (string) $response->getContent());
    }

    /**
     * @return array{0: string, 1: string} the id the invitee will have and the raw `<invitationId>.<secret>` token
     */
    private function seedSentInvitation(?DateTimeImmutable $expiresAt = null): array
    {
        // UUIDv7 shares a timestamp prefix between close-in-time mints, so the whole id (dashes stripped) is the
        // only collision-free local part when a single test seeds several invitees.
        $invitationId = Uuid::generate();
        $email = \sprintf('invitee-%s@erpify.test', \str_replace('-', '', $invitationId));

        $generated = SingleUseToken::mint(
            $expiresAt ?? $this->service(Clock::class)->now()->add(new DateInterval('P3D')),
        );
        $invitation = Invitation::create(
            $invitationId,
            $this->organizationId,
            $email,
            $generated->token,
            Role::VIEWER,
        );
        $invitation->markSent();
        $invitation->pullDomainEvents();
        $this->seedInvitation($invitation);

        return [$invitation->invitedUserId(), $invitationId . '.' . $generated->plaintext()];
    }

    /**
     * @return array<string, string> the six dead-token shapes keyed by cause: malformed, non-existent, wrong
     *                               secret, expired, accepted and revoked
     */
    private function deadTokens(): array
    {
        [, $validToken] = $this->seedSentInvitation();
        $validInvitationId = \substr($validToken, 0, (int) \strpos($validToken, '.'));

        // The lapsed window comes off the clock the acceptance use case reads; a bare `new DateTimeImmutable()`
        // here would make this case depend on the two clocks happening to agree.
        [, $expiredToken] = $this->seedSentInvitation(
            $this->service(Clock::class)->now()->sub(new DateInterval('P1D')),
        );

        [$acceptedUserId, $acceptedToken] = $this->seedSentInvitation();
        $this->post($acceptedToken, self::ORIGIN);
        $this->assertStatus(Response::HTTP_NO_CONTENT);
        $this->service(EntityManagerInterface::class)->clear();
        unset($acceptedUserId);

        // Keyed by cause so a failure names which refusal diverged, and so two cases cannot silently collapse
        // into the same token: a positional list of six stays six however many distinct causes it exercises.
        return [
            'no separator' => 'malformed-no-separator',
            'unknown selector' => Uuid::generate() . '.a-non-existent-secret',
            'wrong secret' => $validInvitationId . '.the-wrong-secret',
            'expired' => $expiredToken,
            'already accepted' => $acceptedToken,
            'revoked' => $this->revokedToken(),
        ];
    }

    /**
     * A withdrawn invitation reaches the accept flow with a token whose secret still verifies, so the only
     * thing refusing it is the `SENT` guard — the same guard the already-accepted case meets. Presenting it
     * pins the enumeration the endpoint claims rather than the branch, which is already reached.
     *
     * @return string the raw `<invitationId>.<secret>` token of an invitation revoked after it was sent
     */
    private function revokedToken(): string
    {
        [, $token] = $this->seedSentInvitation();
        $invitationId = \substr($token, 0, (int) \strpos($token, '.'));

        $invitations = $this->service(InvitationRepository::class);
        $invitation = $invitations->findByIdFresh($invitationId);
        $this->assertInstanceOf(Invitation::class, $invitation);

        $invitation->revoke();
        $invitation->pullDomainEvents();

        $this->seedInvitation($invitation);

        return $token;
    }

    private function idOfTheOnlyAccount(): string
    {
        $ids = $this->connection->fetchFirstColumn('SELECT id FROM identity_user');
        $this->assertCount(1, $ids);
        $this->assertIsString($ids[0]);

        return $ids[0];
    }

    /**
     * Written with the organization in context, and answered with nobody in it, as the anonymous request finds it.
     */
    private function seedInvitation(Invitation $invitation): void
    {
        $this->enterOrganization($this->organizationId);
        $this->service(InvitationRepository::class)->save($invitation);
        $this->service(ScopedTenantContext::class)->reset();
    }

    private function onlyInvitationId(): string
    {
        $id = OwnerConnection::beside($this->connection)->fetchOne('SELECT id FROM iam_invitation LIMIT 1');
        $this->assertIsString($id);

        return $id;
    }

    private function truncate(): void
    {
        OwnerConnection::beside($this->connection)->executeStatement(self::TRUNCATE_SQL);
    }
}
