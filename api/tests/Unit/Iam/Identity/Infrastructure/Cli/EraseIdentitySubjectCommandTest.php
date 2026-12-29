<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Iam\Identity\Infrastructure\Cli;

use Erpify\Iam\Identity\Application\EraseIdentitySubject;
use Erpify\Iam\Identity\Application\FulfilIdentityErasure;
use Erpify\Iam\Identity\Infrastructure\Cli\EraseIdentitySubjectCommand;
use Erpify\Iam\Invitation\Domain\Entity\Invitation;
use Erpify\Iam\Session\Application\PurgeUserSessions;
use Erpify\Organization\Membership\Application\FindMembershipStanding;
use Erpify\Organization\Membership\Application\PurgeUserMembership;
use Erpify\Shared\Access\Domain\Role;
use Erpify\Shared\Audit\Domain\ActorContext;
use Erpify\Shared\Audit\Infrastructure\Persistence\OrderedAuditSubjectTrailErasure;
use Erpify\Tests\Double\Tenancy\FixedTenantContext;
use Erpify\Tests\Double\Tenancy\NoTenantContext;
use Erpify\Tests\Unit\Iam\Identity\Application\AccountActs;
use Erpify\Tests\Unit\Iam\Identity\Application\IdentityImageAttachments;
use Erpify\Tests\Unit\Iam\Identity\Application\InlineTransactionManager;
use Erpify\Tests\Unit\Iam\Identity\Application\InMemoryActiveAdministratorDirectory;
use Erpify\Tests\Unit\Iam\Identity\Application\InMemoryErasureResweepRepository;
use Erpify\Tests\Unit\Iam\Identity\Application\InMemoryOwedAdministratorAlertRepository;
use Erpify\Tests\Unit\Iam\Identity\Application\InMemoryPasswordResetTokenRepository;
use Erpify\Tests\Unit\Iam\Identity\Application\InMemoryRecoverySecretRepository;
use Erpify\Tests\Unit\Iam\Identity\Application\InMemoryTotpFactorRepository;
use Erpify\Tests\Unit\Iam\Identity\Application\InMemoryUserRepository;
use Erpify\Tests\Unit\Iam\Identity\Application\SubjectInvitations;
use Erpify\Tests\Unit\Iam\Identity\Domain\Entity\Mother\UserMother;
use Erpify\Tests\Unit\Iam\Invitation\Application\InMemoryInvitationRepository;
use Erpify\Tests\Unit\Iam\Invitation\Domain\Entity\Mother\InvitationMother;
use Erpify\Tests\Unit\Iam\Session\Application\InMemorySessionRepository;
use Erpify\Tests\Unit\Organization\Membership\Application\InMemoryMembershipRepository;
use Erpify\Tests\Unit\Shared\Audit\Infrastructure\Double\FixedActorContextFactory;
use Erpify\Tests\Unit\Shared\Audit\Infrastructure\Double\RecordingAuditActorAnonymiser;
use Erpify\Tests\Unit\Shared\Audit\Infrastructure\Double\RecordingAuditLogger;
use Erpify\Tests\Unit\Shared\Audit\Infrastructure\Double\RecordingAuditResourceAnonymiser;
use Erpify\Tests\Unit\Shared\Audit\Infrastructure\Double\RecordingAuditSubjectRowLock;
use Erpify\Tests\Unit\Shared\Crypto\InMemoryKeystore;
use Erpify\Tests\Unit\Shared\Event\Infrastructure\Double\RecordingEventStoreSubjectAnonymiser;
use Erpify\Tests\Unit\Shared\Privacy\Application\Double\RecordingPersonReferenceErasure;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * The CLI shares the chained {@see FulfilIdentityErasure} use case with the identity console, so it erases the
 * identity, anonymises the trail and drops the sessions in one operation and enforces the ≥1-active-admin guard.
 * It runs as the `system` actor (no id), so the self-erasure refusal never applies here.
 *
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 * @SuppressWarnings("PHPMD.TooManyPublicMethods") one test per answer of the command
 */
#[CoversClass(EraseIdentitySubjectCommand::class)]
final class EraseIdentitySubjectCommandTest extends TestCase
{
    private const string OTHER_ADMIN_ID = '0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a90';

    public function testRejectsAMalformedUserId(): void
    {
        $tester = $this->tester(new InMemoryUserRepository());

        $exitCode = $tester->execute(['user-id' => 'not-a-uuid']);

        $this->assertSame(Command::INVALID, $exitCode);
        $this->assertStringContainsString('must be a valid UUID', $tester->getDisplay());
    }

    public function testItWantsAnIdOrAnAddressAndNotBoth(): void
    {
        $tester = $this->tester(new InMemoryUserRepository());

        $this->assertSame(Command::INVALID, $tester->execute([]));
        $this->assertSame(
            Command::INVALID,
            $tester->execute(['user-id' => UserMother::DEFAULT_ID, '--by-address' => true, '--force' => true]),
        );
    }

    public function testByAddressItErasesTheAccountAndNeverRepeatsTheAddress(): void
    {
        $users = new InMemoryUserRepository(UserMother::create());
        $tester = $this->tester($users);
        $tester->setInputs([\strtoupper(UserMother::DEFAULT_EMAIL)]);

        $exitCode = $tester->execute(['--by-address' => true, '--force' => true]);

        $this->assertSame(Command::SUCCESS, $exitCode, $tester->getDisplay());
        $this->assertStringContainsString('Erased subject ' . UserMother::DEFAULT_ID, $tester->getDisplay());
        $this->assertStringNotContainsStringIgnoringCase(UserMother::DEFAULT_EMAIL, $tester->getDisplay());
        $this->assertTrue($users->removeCalled);
    }

    /** Never an account, or one that an administrator has erased already. */
    public function testByAddressWithNoAccountItEndsWhatEveryOrganizationHasPending(): void
    {
        $invitations = new InMemoryInvitationRepository(
            InvitationMother::pending('0190b1c2-d3e4-7f5a-8b6c-1d2e3f4a5b01'),
            InvitationMother::pending(
                '0190b1c2-d3e4-7f5a-8b6c-1d2e3f4a5b02',
                organizationId: FixedTenantContext::OTHER_ORGANIZATION_ID,
            ),
        );
        $tester = $this->tester(new InMemoryUserRepository(), invitations: $invitations);

        $tester->setInputs([InvitationMother::DEFAULT_ADDRESS]);
        $this->assertSame(Command::SUCCESS, $tester->execute(['--by-address' => true, '--dry-run' => true]));
        $this->assertInstanceOf(Invitation::class, $invitations->findByIdFresh('0190b1c2-d3e4-7f5a-8b6c-1d2e3f4a5b01'));

        $tester->setInputs([InvitationMother::DEFAULT_ADDRESS]);
        $this->assertSame(Command::SUCCESS, $tester->execute(['--by-address' => true, '--force' => true]));
        $this->assertStringContainsString('that ended: 2.', $tester->getDisplay());
        $this->assertNull($invitations->findByIdFresh('0190b1c2-d3e4-7f5a-8b6c-1d2e3f4a5b01'));
        $this->assertNull($invitations->findByIdFresh('0190b1c2-d3e4-7f5a-8b6c-1d2e3f4a5b02'));
    }

    public function testAnAddressThatCannotBeReadErasesNothing(): void
    {
        $users = new InMemoryUserRepository(UserMother::create());
        $tester = $this->tester($users);

        $exit = $tester->execute(['--by-address' => true, '--force' => true], ['interactive' => false]);

        $this->assertSame(Command::INVALID, $exit);
        $this->assertFalse($users->removeCalled);
    }

    /**
     * @param array<string, bool|int> $options
     */
    #[DataProvider('provideTheAddressIsReadFromAPipeByARunThatCannotBeAskedCases')]
    public function testTheAddressIsReadFromAPipeByARunThatCannotBeAsked(array $options): void
    {
        $users = new InMemoryUserRepository(UserMother::create());
        $tester = $this->tester($users);
        $tester->setInputs([UserMother::DEFAULT_EMAIL]);

        $exit = $tester->execute(['--by-address' => true, '--force' => true], ['interactive' => false, ...$options]);

        $this->assertSame(Command::SUCCESS, $exit, $tester->getDisplay());
        $this->assertTrue($users->removeCalled);
    }

    /** @return iterable<string, array{array<string, bool|int>}> */
    public static function provideTheAddressIsReadFromAPipeByARunThatCannotBeAskedCases(): iterable
    {
        yield '--no-interaction' => [[]];
        yield '--quiet' => [['verbosity' => OutputInterface::VERBOSITY_QUIET]];
        yield '--silent' => [['verbosity' => OutputInterface::VERBOSITY_SILENT]];
    }

    public function testWhyNothingWasErasedIsSaidUnderQuietToo(): void
    {
        $quiet = [
            'interactive' => false,
            'verbosity' => OutputInterface::VERBOSITY_QUIET,
            'capture_stderr_separately' => true,
        ];
        $tester = $this->tester(new InMemoryUserRepository());
        $tester->setInputs(['']);

        $this->assertSame(Command::INVALID, $tester->execute(['--by-address' => true, '--force' => true], $quiet));
        $this->assertStringContainsString('No email address could be read', $tester->getErrorOutput());

        $administrator = $this->testerOverAnAdministrator(new InMemoryUserRepository(UserMother::create()));
        $administrator->execute(['user-id' => UserMother::DEFAULT_ID, '--force' => true], $quiet);
        $this->assertStringContainsString('Erasure refused', $administrator->getErrorOutput());
    }

    /** Whoever types it does not see it, so a mistake has to be told apart from an erasure. */
    public function testAnAddressNobodyKnowsIsAWarningAndNoSuccess(): void
    {
        $tester = $this->tester(new InMemoryUserRepository());
        $tester->setInputs([UserMother::DEFAULT_EMAIL]);

        $exit = $tester->execute(['--by-address' => true, '--force' => true]);

        $this->assertSame(Command::SUCCESS, $exit, 'the same as a well-formed id nobody has');
        $this->assertStringContainsString('[WARNING] Nothing found', $tester->getDisplay());
        $this->assertStringNotContainsString('[OK]', $tester->getDisplay());
        $this->assertStringNotContainsStringIgnoringCase(UserMother::DEFAULT_EMAIL, $tester->getDisplay());
    }

    /** By their id and their organizations, never the address. */
    public function testAnAdministratorRefusedByAddressIsNamedAsByTheirId(): void
    {
        $users = new InMemoryUserRepository(UserMother::create());
        $tester = $this->testerOverAnAdministrator($users);
        $tester->setInputs([UserMother::DEFAULT_EMAIL]);

        $exit = $tester->execute(['--by-address' => true, '--force' => true]);

        $display = $tester->getDisplay();
        $this->assertSame(Command::FAILURE, $exit);
        $this->assertStringContainsString(UserMother::DEFAULT_ID, $display);
        $this->assertStringContainsString(FixedTenantContext::ORGANIZATION_ID, $display);
        $this->assertStringNotContainsString(FixedTenantContext::OTHER_ORGANIZATION_ID, $display);
        $this->assertStringNotContainsStringIgnoringCase(UserMother::DEFAULT_EMAIL, $display);
        $this->assertFalse($users->removeCalled);
    }

    public function testDryRunReportsTheTargetWithoutErasing(): void
    {
        $users = new InMemoryUserRepository(UserMother::create());
        $tester = $this->tester($users);

        $exitCode = $tester->execute(['user-id' => UserMother::DEFAULT_ID, '--dry-run' => true]);

        $this->assertSame(Command::SUCCESS, $exitCode);
        $this->assertStringContainsString('Dry run: nothing was erased.', $tester->getDisplay());
        $this->assertFalse($users->removeCalled);
    }

    public function testForcedRunErasesAndReports(): void
    {
        $users = new InMemoryUserRepository(UserMother::create());
        $tester = $this->tester($users);

        $exitCode = $tester->execute(['user-id' => UserMother::DEFAULT_ID, '--force' => true]);

        $this->assertSame(Command::SUCCESS, $exitCode);
        $this->assertStringContainsString('Erased subject ' . UserMother::DEFAULT_ID, $tester->getDisplay());
        $this->assertTrue($users->removeCalled);
    }

    public function testAnAlreadyErasedSubjectReportsNothingToErase(): void
    {
        $tester = $this->tester(new InMemoryUserRepository());

        $exitCode = $tester->execute(['user-id' => UserMother::DEFAULT_ID, '--force' => true]);

        $this->assertSame(Command::SUCCESS, $exitCode);
        $this->assertStringContainsString('Nothing to erase', $tester->getDisplay());
    }

    public function testErasingAnAdministratorFails(): void
    {
        $users = new InMemoryUserRepository(UserMother::create());
        $tester = $this->testerOverAnAdministrator($users);

        $exitCode = $tester->execute(['user-id' => UserMother::DEFAULT_ID, '--force' => true]);

        $this->assertSame(Command::FAILURE, $exitCode);
        $this->assertStringContainsString('Erasure refused', $tester->getDisplay());
        $this->assertStringContainsString(FixedTenantContext::ORGANIZATION_ID, $tester->getDisplay());
        $this->assertStringNotContainsString(FixedTenantContext::OTHER_ORGANIZATION_ID, $tester->getDisplay());
        $this->assertFalse($users->removeCalled);
    }

    /**
     * An ORDERING pin, not a regression pin: this passes with or without the unattended refusal, because
     * `--force` short-circuits before the confirmation either way. What it fixes in place is that order — the
     * refusal exists to stop a run nobody could answer, never a run that said up front it needed no answer.
     */
    public function testAnUnattendedRunErasesWithForce(): void
    {
        $users = new InMemoryUserRepository(UserMother::create());
        $tester = $this->tester($users);

        $exitCode = $tester->execute(
            ['user-id' => UserMother::DEFAULT_ID, '--force' => true],
            ['interactive' => false],
        );

        $this->assertSame(Command::SUCCESS, $exitCode);
        $this->assertStringContainsString('Erased subject ' . UserMother::DEFAULT_ID, $tester->getDisplay());
        $this->assertTrue($users->removeCalled);
    }

    /**
     * An ORDERING pin, not a regression pin: this passes with or without the unattended refusal, because the
     * dry run short-circuits before the confirmation either way. What it fixes in place is that order — the
     * dry run is the one no-op the operator did express, so it keeps its exit code even where no confirmation
     * could be asked for.
     */
    public function testAnUnattendedDryRunStaysSuccessful(): void
    {
        $users = new InMemoryUserRepository(UserMother::create());
        $tester = $this->tester($users);

        $exitCode = $tester->execute(
            ['user-id' => UserMother::DEFAULT_ID, '--dry-run' => true],
            ['interactive' => false],
        );

        $this->assertSame(Command::SUCCESS, $exitCode);
        $this->assertStringContainsString('Dry run: nothing was erased.', $tester->getDisplay());
        $this->assertFalse($users->removeCalled);
    }

    /**
     * The precedence between the two flags, which nothing else pins. `--force` says "do not ask me"; it does
     * not say "erase". A run passing both asked for a preview and gets one — the only reading under which
     * `--dry-run` is safe to leave in a script that later gains `--force`.
     */
    public function testADryRunKeepsItsNoOpWhenForceIsPassedToo(): void
    {
        $users = new InMemoryUserRepository(UserMother::create());
        $tester = $this->tester($users);

        $exitCode = $tester->execute(
            ['user-id' => UserMother::DEFAULT_ID, '--dry-run' => true, '--force' => true],
            ['interactive' => false],
        );

        $this->assertSame(Command::SUCCESS, $exitCode);
        $this->assertStringContainsString('Dry run: nothing was erased.', $tester->getDisplay());
        $this->assertFalse($users->removeCalled);
    }

    /**
     * The subject still carries ADMIN in one of their two organizations, so the shared guard rejects the erasure until
     * it is demoted. The CLI's `system` actor cannot trip the self-erasure refusal, so this is the guard that binds.
     */
    private function testerOverAnAdministrator(InMemoryUserRepository $users): CommandTester
    {
        $memberships = new InMemoryMembershipRepository();
        $memberships->join(UserMother::DEFAULT_ID, FixedTenantContext::ORGANIZATION_ID, Role::ADMIN);
        $memberships->join(UserMother::DEFAULT_ID, FixedTenantContext::OTHER_ORGANIZATION_ID, Role::EDITOR);

        return $this->tester(
            $users,
            new InMemoryActiveAdministratorDirectory([UserMother::DEFAULT_ID => true]),
            memberships: $memberships,
        );
    }

    private function tester(
        InMemoryUserRepository $users,
        ?InMemoryActiveAdministratorDirectory $directory = null,
        ?InMemoryMembershipRepository $memberships = null,
        InMemoryInvitationRepository $invitations = new InMemoryInvitationRepository(),
    ): CommandTester {
        return new CommandTester($this->commandFor($users, $directory, $memberships, $invitations));
    }

    private function commandFor(
        InMemoryUserRepository $users,
        ?InMemoryActiveAdministratorDirectory $directory = null,
        ?InMemoryMembershipRepository $memberships = null,
        InMemoryInvitationRepository $invitations = new InMemoryInvitationRepository(),
    ): EraseIdentitySubjectCommand {
        $audit = new RecordingAuditLogger();

        $erasure = new FulfilIdentityErasure(
            new EraseIdentitySubject(
                $users,
                new InMemoryPasswordResetTokenRepository(),
                new InMemoryRecoverySecretRepository(),
                new InMemoryTotpFactorRepository(),
                new InMemoryKeystore(),
                new InlineTransactionManager(),
                IdentityImageAttachments::detached(),
                new InMemoryOwedAdministratorAlertRepository(),
            ),
            new OrderedAuditSubjectTrailErasure(
                new RecordingAuditSubjectRowLock(),
                new RecordingAuditActorAnonymiser(matchCount: 0),
                new RecordingAuditResourceAnonymiser(matchCount: 0),
            ),
            new RecordingEventStoreSubjectAnonymiser(),
            $directory ?? new InMemoryActiveAdministratorDirectory([self::OTHER_ADMIN_ID => true]),
            new PurgeUserSessions(new InMemorySessionRepository()),
            new PurgeUserMembership(new InMemoryMembershipRepository()),
            SubjectInvitations::erasureOver($users, $invitations),
            $audit,
            new FixedActorContextFactory(ActorContext::system()),
            new InlineTransactionManager(),
            new InMemoryErasureResweepRepository(),
            new RecordingPersonReferenceErasure(),
            AccountActs::onAPersonOfNoOtherOrganization(),
            new NoTenantContext(),
        );

        return new EraseIdentitySubjectCommand(
            $erasure,
            SubjectInvitations::byAddress($users, $erasure, $invitations),
            new FindMembershipStanding($memberships ?? new InMemoryMembershipRepository()),
        );
    }
}
