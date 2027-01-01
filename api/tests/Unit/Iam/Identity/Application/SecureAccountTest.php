<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Iam\Identity\Application;

use DateTimeImmutable;
use Erpify\Iam\Identity\Application\RecordIdentityAudit;
use Erpify\Iam\Identity\Application\SecureAccount;
use Erpify\Iam\Identity\Domain\Entity\RecoverySecret;
use Erpify\Iam\Identity\Domain\Entity\User;
use Erpify\Iam\Identity\Domain\Enum\SecondFactorState;
use Erpify\Iam\Identity\Domain\Event\PasswordInvalidated;
use Erpify\Iam\Identity\Domain\Event\RecoverySecretRevoked;
use Erpify\Iam\Identity\Domain\Exception\InvalidIdentityTransition;
use Erpify\Iam\Identity\Domain\Exception\UserNotFound;
use Erpify\Iam\Identity\Domain\HashedPassword;
use Erpify\Iam\Session\Application\RevokeAllSessions;
use Erpify\Organization\Membership\Application\FindMembershipStanding;
use Erpify\Organization\Membership\Domain\Entity\Membership;
use Erpify\Shared\Audit\Application\AuditLogger;
use Erpify\Shared\Clock\Domain\SystemClock;
use Erpify\Shared\Uuid\Domain\InvalidUuidException;
use Erpify\Shared\Uuid\Domain\Uuid;
use Erpify\Tests\Double\Clock\FixedClock;
use Erpify\Tests\Double\Tenancy\FixedTenantContext;
use Erpify\Tests\Double\Tenancy\RecordingOrganizationScope;
use Erpify\Tests\Unit\Iam\Identity\Domain\Entity\Mother\TotpFactorMother;
use Erpify\Tests\Unit\Iam\Identity\Domain\Entity\Mother\UserMother;
use Erpify\Tests\Unit\Iam\Session\Application\InMemorySessionRepository;
use Erpify\Tests\Unit\Iam\Session\Application\RecordingSessionSubjectLock;
use Erpify\Tests\Unit\Iam\Session\Domain\Entity\Mother\SessionMother;
use Erpify\Tests\Unit\Organization\Membership\Application\InMemoryMembershipRepository;
use Erpify\Tests\Unit\Shared\Persistence\Double\LockOrderJournal;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Throwable;

/**
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects") the stores of every way into an account
 */
#[CoversClass(SecureAccount::class)]
final class SecureAccountTest extends TestCase
{
    private InMemoryPasswordResetTokenRepository $resetTokens;

    private InMemoryRecoverySecretRepository $recoverySecrets;

    private InMemorySessionRepository $sessions;

    private InMemoryMembershipRepository $memberships;

    private RecordingEventBus $events;

    private InlineTransactionManager $transactions;

    /** @var list<array{string, ?string}> the action of each audit row, and the organization it was written for */
    private array $written = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->resetTokens = new InMemoryPasswordResetTokenRepository();
        $recoverySecret = RecoverySecret::mint(UserMother::DEFAULT_ID, $this->now())->secret;
        $recoverySecret->pullDomainEvents();
        $this->recoverySecrets = new InMemoryRecoverySecretRepository($recoverySecret);
        $this->sessions = new InMemorySessionRepository(SessionMother::active(userId: UserMother::DEFAULT_ID));
        $this->memberships = new InMemoryMembershipRepository();
        $this->events = new RecordingEventBus();
        $this->transactions = new InlineTransactionManager();
    }

    #[Test]
    public function everyWayInWithoutANewPasswordIsClosed(): void
    {
        $user = UserMother::create();

        $secondFactor = $this->secure($user);

        $this->assertSame('unknown', $user->passwordHash()?->toString());
        $this->assertTrue($user->isActive());
        $this->assertSame([UserMother::DEFAULT_ID], $this->resetTokens->deleteAllForUserCalls);
        $this->assertCount(1, $this->recoverySecrets->removed);
        $this->assertSame([], $this->sessions->findByUserId(UserMother::DEFAULT_ID));
        $this->assertSame(
            [PasswordInvalidated::class, RecoverySecretRevoked::class],
            \array_map(static fn (object $event): string => $event::class, $this->events->publishedEvents),
        );
        $this->assertSame(SecondFactorState::NotEnabled, $secondFactor);
    }

    #[Test]
    public function theSecondFactorStaysAndIsAnswered(): void
    {
        $factors = new InMemoryTotpFactorRepository(TotpFactorMother::enabledFor());

        $this->assertSame(SecondFactorState::Enabled, $this->secure(UserMother::create(), $factors));
        $this->assertSame([], $factors->removed);
    }

    /**
     * @param list<string>  $memberOf
     * @param list<?string> $writtenFor
     */
    #[Test]
    #[DataProvider('provideEachOrganizationOfThePersonHasTheRowCases')]
    public function eachOrganizationOfThePersonHasTheRow(array $memberOf, array $writtenFor): void
    {
        foreach ($memberOf as $organizationId) {
            $this->memberships->save(Membership::grant(Uuid::generate(), UserMother::DEFAULT_ID, $organizationId));
        }

        $this->secure(UserMother::create());

        $this->assertSame(
            \array_map(static fn (?string $organizationId): array => ['ACCOUNT_SECURED', $organizationId], $writtenFor),
            $this->written,
        );
    }

    /**
     * @return iterable<string, array{list<string>, list<?string>}>
     */
    public static function provideEachOrganizationOfThePersonHasTheRowCases(): iterable
    {
        $one = FixedTenantContext::ORGANIZATION_ID;
        $another = FixedTenantContext::OTHER_ORGANIZATION_ID;

        yield 'of two' => [[$one, $another], [$one, $another]];
        yield 'of one' => [[$one], [$one]];
        yield 'of none, so it is in the trail of nobody' => [[], [null]];
    }

    #[Test]
    public function theIdentityThenTheRecoverySecretThenTheSessionsAreLockedInOneUnitOfWork(): void
    {
        $inside = [];
        $this->sessions->onRevokeAll = function () use (&$inside): void {
            $inside[] = $this->transactions->inside;
        };
        $journal = new LockOrderJournal();
        $this->resetTokens->lockOrderJournal = $journal;
        $this->recoverySecrets->lockOrderJournal = $journal;
        $this->sessions->lockOrderJournal = $journal;
        $users = new InMemoryUserRepository(UserMother::create());
        $users->lockOrderJournal = $journal;

        $this->useCase($users)->run(UserMother::DEFAULT_ID, $this->unknown());

        $this->assertSame(
            [LockOrderJournal::IDENTITY_USER, LockOrderJournal::RECOVERY_SECRET, LockOrderJournal::IAM_SESSION],
            \array_values(\array_filter(
                $journal->crossTableOrder(),
                static fn (string $table): bool => LockOrderJournal::PASSWORD_RESET_TOKEN !== $table,
            )),
        );
        $this->assertSame(LockOrderJournal::IDENTITY_USER, $journal->crossTableOrder()[0] ?? null);
        $this->assertSame([true], $inside);
    }

    #[Test]
    public function anAccountSecuredAgainLosesThePasswordSetInBetween(): void
    {
        $user = UserMother::create();
        $this->secure($user);
        $user->resetPassword(HashedPassword::fromHash('chosen since'));

        $this->secure($user);

        $this->assertSame('unknown', $user->passwordHash()?->toString());
        $this->assertCount(1, $this->recoverySecrets->removed, 'there was none left to withdraw');
    }

    #[Test]
    #[DataProvider('provideAnAccountThatNeverHadAPasswordIsRefusedCases')]
    public function anAccountThatNeverHadAPasswordIsRefused(User $user): void
    {
        $this->expectException(InvalidIdentityTransition::class);

        try {
            $this->secure($user);
        } finally {
            $this->assertSame([], $this->written);
            $this->assertSame([], $this->recoverySecrets->removed);
            $this->assertCount(1, $this->sessions->findByUserId(UserMother::DEFAULT_ID));
        }
    }

    /**
     * @return iterable<string, array{User}>
     */
    public static function provideAnAccountThatNeverHadAPasswordIsRefusedCases(): iterable
    {
        yield 'invited' => [UserMother::invited()];
        yield 'invitation withdrawn' => [UserMother::revoked()];
    }

    /**
     * @param class-string<Throwable> $refusal
     */
    #[Test]
    #[DataProvider('provideAnIdOfNobodyIsRefusedCases')]
    public function anIdOfNobodyIsRefused(string $id, string $refusal): void
    {
        $this->expectException($refusal);

        $this->useCase(new InMemoryUserRepository())->run($id, $this->unknown());
    }

    /**
     * @return iterable<string, array{string, class-string<Throwable>}>
     */
    public static function provideAnIdOfNobodyIsRefusedCases(): iterable
    {
        yield 'unknown' => [UserMother::DEFAULT_ID, UserNotFound::class];
        yield 'malformed' => ['not-a-uuid', InvalidUuidException::class];
    }

    private function secure(
        User $user,
        InMemoryTotpFactorRepository $factors = new InMemoryTotpFactorRepository(),
    ): SecondFactorState {
        return $this->useCase(new InMemoryUserRepository($user), $factors)
            ->run(UserMother::DEFAULT_ID, $this->unknown())
        ;
    }

    private function useCase(
        InMemoryUserRepository $users,
        InMemoryTotpFactorRepository $factors = new InMemoryTotpFactorRepository(),
    ): SecureAccount {
        $scope = new RecordingOrganizationScope();
        $standings = new FindMembershipStanding($this->memberships);
        $trail = $this->createStub(AuditLogger::class);
        $trail->method('log')->willReturnCallback(function (string $action) use ($scope): void {
            $this->written[] = [$action, $scope->current];
        });

        return new SecureAccount(
            $users,
            $this->resetTokens,
            $this->recoverySecrets,
            $factors,
            new RevokeAllSessions(
                $this->sessions,
                new RecordingEventBus(),
                new InlineTransactionManager(),
                new FixedClock($this->now()),
                new RecordingSessionSubjectLock(),
            ),
            $standings,
            $scope,
            new RecordIdentityAudit($trail, $standings, $scope),
            $this->events,
            $this->transactions,
        );
    }

    private function unknown(): HashedPassword
    {
        return HashedPassword::fromHash('unknown');
    }

    private function now(): DateTimeImmutable
    {
        return SystemClock::now();
    }
}
