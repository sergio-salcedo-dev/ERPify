<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Iam\Invitation;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManagerInterface;
use Erpify\Iam\Identity\Application\RecordInvitationAudit;
use Erpify\Iam\Identity\Domain\HashedPassword;
use Erpify\Iam\Identity\Domain\Repository\UserRepository;
use Erpify\Iam\Invitation\Application\AcceptInvitation;
use Erpify\Iam\Invitation\Application\RevokeInvitation;
use Erpify\Iam\Invitation\Application\SendInvitation;
use Erpify\Iam\Invitation\Domain\Entity\Invitation;
use Erpify\Iam\Invitation\Domain\Repository\InvitationRepository;
use Erpify\Organization\Membership\Application\PurgeUserMembership;
use Erpify\Organization\Membership\Domain\Repository\MembershipRepository;
use Erpify\Organization\Organization\Domain\Entity\Organization;
use Erpify\Organization\Organization\Domain\Repository\OrganizationRepository;
use Erpify\Shared\Access\Domain\Role;
use Erpify\Shared\Clock\Domain\SystemClock;
use Erpify\Shared\Event\Domain\EventBus;
use Erpify\Shared\Persistence\Application\TransactionManager;
use Erpify\Shared\Token\Domain\SingleUseToken;
use Erpify\Shared\Uuid\Domain\Uuid;
use Erpify\Tests\Functional\ResolvesContainerServices;
use Erpify\Tests\Support\Database\OwnerConnection;
use LogicException;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * An invitee accepting while an administrator revokes ends in exactly one of two states: a member who is in
 * service, or nobody — never an active person without a membership, nor a withdrawn one still holding theirs.
 *
 * Both sides are the real use cases on two connections. This process runs the one that wins and, from inside its
 * open transaction, starts the other in a separate process (`Fixtures/contend-for-invitation.php`); it commits only
 * once the server reports that contender waiting on this transaction, so the interleaving is observed, not timed.
 *
 * The rows are COMMITTED, because the contender has to see them, and truncated however the test ends.
 *
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 */
#[CoversClass(AcceptInvitation::class)]
#[CoversClass(RevokeInvitation::class)]
final class AcceptRacingARevocationFunctionalTest extends KernelTestCase
{
    use ResolvesContainerServices;

    private const string TRUNCATE_SQL
        = 'TRUNCATE iam_invitation, iam_session, membership, organization, identity_user, event_store, audit_log '
        . 'CASCADE';

    private const float CONTENDER_DEADLINE_SECONDS = 60.0;

    private Connection $connection;

    private ?Connection $outside = null;

    /** @var resource|null */
    private $contender;

    /** @var resource|null */
    private $contenderOutput;

    private string $acceptToken;

    private string $inviteeId;

    #[Override]
    protected function setUp(): void
    {
        self::bootKernel();

        $this->connection = $this->service(EntityManagerInterface::class)->getConnection();
        OwnerConnection::beside($this->connection)->executeStatement(self::TRUNCATE_SQL);

        $this->service(OrganizationRepository::class)->save(Organization::provision(Uuid::generate(), 'ACME'));
        $this->acceptToken = $this->service(SendInvitation::class)
            ->invite('raced@erpify.test', Role::EDITOR)
            ->acceptToken
        ;
        $this->inviteeId = $this->text('SELECT id FROM identity_user');
        $this->service(EntityManagerInterface::class)->clear();
    }

    protected function tearDown(): void
    {
        if (\is_resource($this->contender)) {
            \proc_terminate($this->contender, 9);
            \proc_close($this->contender);
            $this->contender = null;
        }

        $this->outside?->close();
        $this->outside = null;

        if (isset($this->connection)) {
            OwnerConnection::beside($this->connection)->executeStatement(self::TRUNCATE_SQL);
        }

        parent::tearDown();
    }

    #[Test]
    public function aRevocationArrivingBehindAnAcceptanceRevokesNothing(): void
    {
        $this->service(AcceptInvitation::class)->accept(
            $this->acceptToken,
            function (): HashedPassword {
                // Runs with the invitation row locked and nothing committed.
                $this->startContender('revoke', $this->inviteeId);

                return HashedPassword::fromHash('hashed-password-placeholder');
            },
        );

        $this->assertSame('revocable-invitation-not-found', $this->contenderOutcome());
        $this->assertOutcome(invitation: 'ACCEPTED', identity: 'ACTIVE', memberships: 1);
    }

    #[Test]
    public function anAcceptanceArrivingBehindARevocationAdmitsNobody(): void
    {
        $this->revocationMetByAnAcceptance()->revokeForInvitedUser($this->inviteeId);

        $this->assertSame('invalid-token', $this->contenderOutcome());
        $this->assertOutcome(invitation: 'REVOKED', identity: 'REVOKED', memberships: 0);
    }

    /**
     * With a second live invitation the two sides lock different invitation rows, so the identity row is the only
     * thing they meet on: an acceptance that read it unlocked would put `ACTIVE` over a committed withdrawal.
     */
    #[Test]
    public function revokingAnotherInvitationOfTheSamePersonStillStopsTheAcceptance(): void
    {
        $otherId = $this->sendAnotherInvitation();

        $this->revocationMetByAnAcceptance()->revoke($otherId);

        $this->assertSame('invalid-token', $this->contenderOutcome());
        $this->assertSame('REVOKED', $this->invitationStatus($otherId));
        $this->assertSame('SENT', $this->invitationStatus($this->acceptedId()));
        $this->assertIdentity('REVOKED', memberships: 0);
    }

    #[Test]
    public function revokingAnotherInvitationBehindAnAcceptanceKeepsTheMember(): void
    {
        $otherId = $this->sendAnotherInvitation();

        $this->service(AcceptInvitation::class)->accept(
            $this->acceptToken,
            function () use ($otherId): HashedPassword {
                $this->startContender('revoke-by-id', $otherId);

                return HashedPassword::fromHash('hashed-password-placeholder');
            },
        );

        $this->assertSame('done', $this->contenderOutcome());
        $this->assertSame('REVOKED', $this->invitationStatus($otherId));
        $this->assertSame('ACCEPTED', $this->invitationStatus($this->acceptedId()));
        $this->assertIdentity('ACTIVE', memberships: 1);
    }

    /**
     * The real revocation, which lets an acceptance start once it has written everything and committed nothing.
     */
    private function revocationMetByAnAcceptance(): RevokeInvitation
    {
        return new RevokeInvitation(
            $this->service(InvitationRepository::class),
            $this->service(UserRepository::class),
            new PurgeUserMembership(new ProbingMembershipRepository(
                $this->service(MembershipRepository::class),
                fn () => $this->startContender('accept', $this->acceptToken),
            )),
            $this->service(EventBus::class),
            $this->service(TransactionManager::class),
            $this->service(RecordInvitationAudit::class),
        );
    }

    /**
     * No use case sends a second invitation to the same person; the schema admits one, and the revocation by id is
     * written for it.
     */
    private function sendAnotherInvitation(): string
    {
        $token = SingleUseToken::mint(SystemClock::now()->modify('+3 days'))->token;
        $invitation = Invitation::create(
            Uuid::generate(),
            $this->text('SELECT id FROM organization'),
            $this->inviteeId,
            $token,
        );
        $invitation->markSent();
        $this->service(InvitationRepository::class)->save($invitation);
        $this->service(EntityManagerInterface::class)->clear();

        return $invitation->getId() ?? throw new LogicException('A created invitation has an id.');
    }

    private function acceptedId(): string
    {
        return \explode('.', $this->acceptToken, 2)[0];
    }

    private function invitationStatus(string $id): string
    {
        return $this->text('SELECT status FROM iam_invitation WHERE id = :id', ['id' => $id]);
    }

    private function assertOutcome(string $invitation, string $identity, int $memberships): void
    {
        $this->assertSame($invitation, $this->text('SELECT status FROM iam_invitation'));
        $this->assertIdentity($identity, $memberships);
    }

    private function assertIdentity(string $identity, int $memberships): void
    {
        $this->assertSame($identity, $this->text('SELECT status FROM identity_user'));
        $this->assertSame((string) $memberships, $this->text('SELECT COUNT(*) FROM membership'));
    }

    /**
     * Returns once the server reports the contender blocked by this connection's transaction.
     */
    private function startContender(string $side, string $subject): void
    {
        $process = \proc_open(
            [PHP_BINARY, __DIR__ . '/Fixtures/contend-for-invitation.php', $side],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w']],
            $pipes,
        );
        $this->assertIsResource($process, 'the contending process started');
        $this->contender = $process;

        [$stdin, $stdout] = [$pipes[0] ?? null, $pipes[1] ?? null];
        $this->assertIsResource($stdin);
        $this->assertIsResource($stdout);
        $this->contenderOutput = $stdout;
        \fwrite($stdin, $subject);
        \fclose($stdin);

        $holder = $this->connection->fetchOne('SELECT pg_backend_pid()');
        $this->assertIsInt($holder);
        $deadline = \microtime(true) + self::CONTENDER_DEADLINE_SECONDS;

        while (!$this->someoneWaitsFor($holder)) {
            if (\microtime(true) > $deadline || !\proc_get_status($process)['running']) {
                $this->fail('the contender never waited on the open transaction, so the race was not staged');
            }

            \usleep(20_000);
        }
    }

    private function someoneWaitsFor(int $holder): bool
    {
        $this->outside ??= DriverManager::getConnection($this->connection->getParams());

        return (bool) $this->outside->fetchOne(
            'SELECT EXISTS (SELECT 1 FROM pg_stat_activity WHERE :holder = ANY (pg_blocking_pids(pid)))',
            ['holder' => $holder],
        );
    }

    private function contenderOutcome(): string
    {
        $this->assertIsResource($this->contender, 'no contender was started, so nothing raced');
        $this->assertIsResource($this->contenderOutput);

        $outcome = \trim((string) \stream_get_contents($this->contenderOutput));
        \fclose($this->contenderOutput);
        $exitCode = \proc_close($this->contender);
        $this->contender = null;
        $this->assertSame(0, $exitCode, 'the contending process exited cleanly');

        return $outcome;
    }

    /**
     * @param array<string, string> $parameters
     */
    private function text(string $sql, array $parameters = []): string
    {
        $value = $this->connection->fetchOne($sql, $parameters);
        $this->assertTrue(\is_string($value) || \is_int($value));

        return (string) $value;
    }
}
