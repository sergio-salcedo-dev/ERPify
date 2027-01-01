<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Iam\Identity;

use Doctrine\DBAL\Connection;
use Erpify\Iam\Identity\Application\CompletePasswordReset;
use Erpify\Iam\Identity\Application\SecureAccount;
use Erpify\Iam\Identity\Domain\Entity\PasswordResetToken;
use Erpify\Iam\Identity\Domain\Entity\RecoverySecret;
use Erpify\Iam\Identity\Domain\HashedPassword;
use Erpify\Iam\Identity\Domain\Repository\PasswordResetTokenRepository;
use Erpify\Iam\Identity\Domain\Repository\RecoverySecretRepository;
use Erpify\Iam\Identity\Infrastructure\Cli\SecureAccountCommand;
use Erpify\Iam\Identity\Infrastructure\Security\PasswordHasher;
use Erpify\Shared\Clock\Domain\Clock;
use Erpify\Shared\Persistence\Application\TransactionManager;
use Erpify\Shared\Token\Domain\SingleUseToken;
use Erpify\Shared\Uuid\Domain\Uuid;
use Erpify\Tests\Functional\Iam\RunsARivalProcess;
use Erpify\Tests\Functional\LosesTheConnectionAtCommit;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Process\Process;

/**
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects") every way into an account is seated through its own aggregate
 * @SuppressWarnings("PHPMD.TooManyPublicMethods") one method per way in, and per answer the operator can get
 * @SuppressWarnings("PHPMD.UnusedPrivateMethod") the trait that plants the rows calls the connection of the owner
 */
#[CoversClass(SecureAccountCommand::class)]
#[CoversClass(SecureAccount::class)]
final class SecureAccountCommandFunctionalTest extends KernelTestCase
{
    use LosesTheConnectionAtCommit;
    use PlantsRowsNamingAPerson;
    use RunsARivalProcess;
    use RunsTheOperatorsConsole;

    private const string PASSWORD = 'the password the intruder knows';

    #[Override]
    protected function setUp(): void
    {
        self::bootKernel();
        $this->seatSomebodyOfTwoOrganizations();
    }

    protected function tearDown(): void
    {
        $this->empty();
        parent::tearDown();
    }

    #[Test]
    public function everyWayInIsClosedInEveryOrganization(): void
    {
        $this->givePassword(self::PASSWORD);
        $this->session($this->here);
        $this->session($this->elsewhere);
        $this->sendResetLink();
        $this->mintRecoverySecret();
        $standings = $this->standings();

        [$exit, $said] = $this->secure($this->person);

        $this->assertSame(Command::SUCCESS, $exit, $said);
        $this->assertStringNotContainsString('@', $said);
        $this->assertStringContainsString('It has no second factor', $said);
        $this->assertFalse($this->service(PasswordHasher::class)->verify(self::PASSWORD, $this->passwordHash()));
        $this->assertSame(
            [0, 0, 0],
            [
                $this->howMany("SELECT count(*) FROM iam_session WHERE status = 'ACTIVE'"),
                $this->howMany('SELECT count(*) FROM identity_password_reset_token'),
                $this->howMany('SELECT count(*) FROM identity_recovery_secret'),
            ],
            'sessions, reset links and recovery secrets left',
        );
        $this->assertSame($standings, $this->standings(), 'who belongs where, and as what, is not its to change');
        $this->assertEqualsCanonicalizing(
            [['system', $this->here], ['system', $this->elsewhere]],
            $this->owner->fetchAllNumeric(
                "SELECT actor_type, organization_id FROM audit_log WHERE action = 'ACCOUNT_SECURED' "
                . 'AND resource_id = ?',
                [$this->person],
            ),
        );
        $this->assertEqualsCanonicalizing(
            [
                'erpify.iam.identity.password-invalidated',
                'erpify.iam.identity.recovery-secret-revoked',
                'erpify.iam.session.all-revoked',
            ],
            $this->owner->fetchFirstColumn('SELECT event_name FROM event_store WHERE aggregate_id = ?', [
                $this->person,
            ]),
        );
    }

    #[Test]
    public function aLockedSecondFactorIsSaidWithTheCommandThatResetsIt(): void
    {
        $this->plantSecondFactor($this->person);

        [, $said] = $this->secure($this->person);

        $this->assertStringContainsString('Its second factor was kept, and setting the password asks', $said);
        $this->assertStringNotContainsString('--confirm-locked', $said);

        $this->owner->executeStatement('UPDATE identity_totp_factor SET second_step_locked_at = NOW()');

        [, $said] = $this->secure($this->person);

        $this->assertStringContainsString('is locked after too many wrong codes', $said);
        $this->assertStringContainsString('identity:second-factor:reset with --confirm-locked', $said);
    }

    /** The way back the procedure sends its owner by: the command closes it for nobody but whoever is in. */
    #[Test]
    public function itsOwnerSetsANewPasswordWithALinkSentAfterwards(): void
    {
        $this->secure($this->person);
        $hasher = $this->service(PasswordHasher::class);

        $this->service(CompletePasswordReset::class)->complete(
            $this->sendResetLink(),
            static fn (): HashedPassword => HashedPassword::fromHash($hasher->hash('a password of their own')),
        );

        $this->assertTrue($hasher->verify('a password of their own', $this->passwordHash()));
    }

    #[Test]
    public function itCanBeRunAgain(): void
    {
        $this->secure($this->person);
        $first = $this->passwordHash();

        [$exit, $said] = $this->secure($this->person);

        $this->assertSame(Command::SUCCESS, $exit, $said);
        $this->assertNotSame($first, $this->passwordHash());
    }

    /**
     * @param array<string, bool|string> $arguments
     */
    #[Test]
    #[DataProvider('provideARunThatWasNotConfirmedChangesNothingCases')]
    public function aRunThatWasNotConfirmedChangesNothing(array $arguments, int $expected): void
    {
        $session = $this->session($this->here);

        [$exit, $said] = $this->type('identity:account:secure', ['userId' => $this->person, ...$arguments]);

        $this->assertSame($expected, $exit, $said);
        $this->assertSame('a-hash', $this->passwordHash());
        $this->assertSame('ACTIVE', $this->owner->fetchOne('SELECT status FROM iam_session WHERE id = ?', [$session]));
    }

    /**
     * @return iterable<string, array{array<string, bool|string>, int}>
     */
    public static function provideARunThatWasNotConfirmedChangesNothingCases(): iterable
    {
        yield 'nobody there to ask' => [[], Command::INVALID];
        yield 'a dry run' => [['--dry-run' => true], Command::SUCCESS];
        yield 'a dry run, whatever else was given' => [['--dry-run' => true, '--force' => true], Command::SUCCESS];
    }

    #[Test]
    public function whoCannotBeSecuredIsRefused(): void
    {
        $invited = $this->account('invited@erpify.test', null, 'INVITED');

        foreach ([Uuid::generate(), 'not-a-uuid', $invited] as $nobody) {
            [$exit, $said] = $this->secure($nobody);

            $this->assertSame(Command::INVALID, $exit, $said);
            $this->assertStringContainsString('Nothing was changed', $said);
        }

        $this->assertSame(0, $this->howMany('SELECT count(*) FROM audit_log'));
    }

    #[Test]
    public function aFailureAtTheLastWriteUndoesAllOfIt(): void
    {
        $this->session($this->here);
        $this->sendResetLink();
        $this->mintRecoverySecret();
        $this->owner->executeStatement(<<<'SQL'
            CREATE FUNCTION fail_the_row() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN RAISE EXCEPTION 'no row is written'; END $$
            SQL);
        $this->owner->executeStatement(
            'CREATE TRIGGER fails_the_row BEFORE INSERT ON audit_log FOR EACH ROW EXECUTE FUNCTION fail_the_row()',
        );

        try {
            [$exit, $said] = $this->secure($this->person);
        } finally {
            $this->owner->executeStatement('DROP FUNCTION fail_the_row() CASCADE');
        }

        $this->assertSame(Command::FAILURE, $exit, $said);
        $this->assertStringContainsString('It failed and nothing was changed', $said);
        $this->assertSame('a-hash', $this->passwordHash());
        $this->assertSame(
            [1, 1, 1],
            [
                $this->howMany("SELECT count(*) FROM iam_session WHERE status = 'ACTIVE'"),
                $this->howMany('SELECT count(*) FROM identity_password_reset_token'),
                $this->howMany('SELECT count(*) FROM identity_recovery_secret'),
            ],
        );
    }

    #[Test]
    public function aConnectionLostAtTheCommitIsSaidNotToBeKnown(): void
    {
        [$exit, $said] = $this->losingTheConnectionAtTheCommitOf(
            $this->owner,
            'INSERT ON audit_log',
            fn (): array => $this->secure($this->person),
        );

        $this->assertSame(Command::FAILURE, $exit, $said);
        $this->assertStringContainsString('the account may be secured', $said);
    }

    /**
     * Whoever holds the account acts from another connection, with the old password or an old link already proven, and
     * waits for the row the act holds. What they would have got has to be refused when it is their turn.
     */
    #[Test]
    #[DataProvider('provideWhatTheIntruderHadUnderWayIsRefusedCases')]
    public function whatTheIntruderHadUnderWayIsRefused(string $act, string $refusal): void
    {
        $subject = match ($act) {
            'complete-reset' => $this->sendResetLink(),
            'redeem' => $this->mintRecoverySecret(),
            'accept-with-the-account' => $this->plantPendingInvitation(
                'both@erpify.test',
                $this->seatOrganization(Uuid::generate()),
            ),
            default => $this->person,
        };

        $rival = $this->service(TransactionManager::class)->transactional(
            function () use ($act, $subject): Process {
                $this->service(SecureAccount::class)->run($this->person, HashedPassword::fromHash('unknown'));
                $rival = $this->rival($act, null, $subject);
                $this->untilItWaitsFor($this->service(Connection::class), $rival);

                return $rival;
            },
        );

        $this->assertSame($refusal, $this->outcomeOf($rival));
        $this->assertSame('unknown', $this->passwordHash());
        $this->assertSame(0, $this->howMany('SELECT count(*) FROM identity_recovery_secret'));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function provideWhatTheIntruderHadUnderWayIsRefusedCases(): iterable
    {
        yield 'a reset link being used' => ['complete-reset', 'invalid-token'];
        yield 'a recovery secret being used' => ['redeem', 'invalid-token'];
        yield 'an invitation being accepted' => ['accept-with-the-account', 'invalid-current-password'];
        yield 'a password being changed' => ['change-password', 'invalid-current-password'];
        yield 'a recovery secret being revoked' => ['revoke-recovery-secret', 'invalid-current-password'];
        yield 'a recovery secret being minted' => ['mint-recovery-secret', 'invalid-current-password'];
    }

    /**
     * @return array{int, string} the exit code, and what was said on either output
     */
    private function secure(string $userId): array
    {
        return $this->type('identity:account:secure', ['userId' => $userId, '--force' => true]);
    }

    #[Override]
    private function owner(): Connection
    {
        return $this->owner;
    }

    private function givePassword(string $password): void
    {
        $this->owner->executeStatement('UPDATE identity_user SET password_hash = ? WHERE id = ?', [
            $this->service(PasswordHasher::class)->hash($password),
            $this->person,
        ]);
    }

    private function passwordHash(): string
    {
        $hash = $this->owner->fetchOne('SELECT password_hash FROM identity_user WHERE id = ?', [$this->person]);
        $this->assertIsString($hash);

        return $hash;
    }

    /** @return string what the link carries */
    private function sendResetLink(): string
    {
        $id = Uuid::generate();
        $generated = SingleUseToken::mint($this->service(Clock::class)->now()->modify('+1 hour'));
        $token = PasswordResetToken::issue($id, $this->person, $generated->token);
        $token->pullDomainEvents();
        $this->service(PasswordResetTokenRepository::class)->save($token);

        return $id . '.' . $generated->plaintext();
    }

    /** @return string what its owner keeps */
    private function mintRecoverySecret(): string
    {
        $minted = RecoverySecret::mint($this->person, $this->service(Clock::class)->now());
        $minted->secret->pullDomainEvents();
        $this->service(RecoverySecretRepository::class)->save($minted->secret);

        return $minted->plaintext();
    }

    /**
     * @return list<list<mixed>>
     */
    private function standings(): array
    {
        return $this->owner->fetchAllNumeric('SELECT organization_id, roles, status FROM membership ORDER BY id');
    }

    /**
     * @param literal-string $sql
     */
    private function howMany(string $sql): int
    {
        $count = $this->owner->fetchOne($sql);
        $this->assertIsNumeric($count);

        return (int) $count;
    }
}
