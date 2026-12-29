<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Iam\Identity;

use Doctrine\DBAL\Connection;
use Erpify\Documents\Document\Infrastructure\Persistence\Doctrine\DbalDocumentCustodyActorPersonReferences;
use Erpify\Documents\Document\Infrastructure\Persistence\Doctrine\DbalDocumentUploaderPersonReferences;
use Erpify\Documents\Document\Infrastructure\Persistence\Doctrine\DbalUploadIntentActorPersonReferences;
use Erpify\Iam\Identity\Application\ErasureResweepIncomplete;
use Erpify\Iam\Identity\Application\LeaveOrganization;
use Erpify\Iam\Identity\Application\ReconcileErasedSubjectReferences;
use Erpify\Iam\Identity\Application\ReconcilePeopleOfOrganizations;
use Erpify\Iam\Identity\Application\RemoveFromOrganization;
use Erpify\Iam\Identity\Application\ResweepErasedSubjects;
use Erpify\Iam\Identity\Application\ReturnedSubjects;
use Erpify\Iam\Identity\Application\StrayPersonReferences;
use Erpify\Iam\Identity\Domain\Entity\ErasureResweep;
use Erpify\Iam\Identity\Domain\Repository\ErasureResweepRepository;
use Erpify\Iam\Identity\Infrastructure\Cli\ReconcileErasedSubjectReferencesCommand;
use Erpify\Iam\Identity\Infrastructure\Cli\RemoveMembershipCommand;
use Erpify\Iam\Identity\Infrastructure\Persistence\Doctrine\DbalOwedAdministratorAlertPersonReferences;
use Erpify\Iam\Identity\Infrastructure\Persistence\Doctrine\DbalPeopleOfEveryOrganization;
use Erpify\Iam\Identity\Infrastructure\Persistence\Doctrine\DoctrineErasureResweepRepository;
use Erpify\Iam\Invitation\Application\OrganizationInvitations;
use Erpify\Iam\Invitation\Application\PurgeUserInvitations;
use Erpify\Iam\Invitation\Infrastructure\Persistence\Doctrine\DbalInvitationPersonReferences;
use Erpify\Iam\Invitation\Infrastructure\Persistence\Doctrine\DoctrineInvitationRepository;
use Erpify\Iam\Session\Infrastructure\Persistence\Doctrine\DbalSessionPersonReferences;
use Erpify\Shared\Access\Domain\Role;
use Erpify\Shared\Audit\Infrastructure\Persistence\DbalPeopleNamedByOrganization;
use Erpify\Shared\Audit\Infrastructure\Persistence\OrderedAuditSubjectTrailErasure;
use Erpify\Shared\Clock\Domain\SystemClock;
use Erpify\Shared\Persistence\Application\TimeRanOut;
use Erpify\Shared\Privacy\Application\OrganizationPersonReferenceSource;
use Erpify\Shared\Tenancy\Application\OrganizationScope;
use Erpify\Shared\Tenancy\Infrastructure\ScopedTenantContext;
use Erpify\Shared\Uuid\Domain\Uuid;
use Erpify\Tests\Double\Tenancy\FixedTenantContext;
use Erpify\Tests\Functional\ResolvesContainerServices;
use Erpify\Tests\Functional\SeatsAnOrganization;
use Erpify\Tests\Support\Database\OwnerConnection;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\ApplicationTester;

/**
 * What comes after somebody was removed from an organization: the late rows the re-sweep takes, the control that finds
 * what was left, and the operator's command that repairs it.
 *
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 * @SuppressWarnings("PHPMD.TooManyPublicMethods") one case for each thing a removal can leave behind
 */
#[CoversClass(LeaveOrganization::class)]
#[CoversClass(ResweepErasedSubjects::class)]
#[CoversClass(ReturnedSubjects::class)]
#[CoversClass(OrganizationInvitations::class)]
#[CoversClass(DoctrineErasureResweepRepository::class)]
#[CoversClass(ReconcilePeopleOfOrganizations::class)]
#[CoversClass(DbalPeopleOfEveryOrganization::class)]
#[CoversClass(RemoveMembershipCommand::class)]
#[CoversClass(ErasureResweep::class)]
#[CoversClass(OrderedAuditSubjectTrailErasure::class)]
#[CoversClass(DoctrineInvitationRepository::class)]
#[CoversClass(PurgeUserInvitations::class)]
#[CoversClass(StrayPersonReferences::class)]
#[CoversClass(ReconcileErasedSubjectReferencesCommand::class)]
#[CoversClass(DbalPeopleNamedByOrganization::class)]
#[CoversClass(DbalUploadIntentActorPersonReferences::class)]
#[CoversClass(DbalDocumentCustodyActorPersonReferences::class)]
#[CoversClass(DbalDocumentUploaderPersonReferences::class)]
#[CoversClass(DbalOwedAdministratorAlertPersonReferences::class)]
#[CoversClass(DbalInvitationPersonReferences::class)]
#[CoversClass(DbalSessionPersonReferences::class)]
final class WhatARemovalLeavesBehindFunctionalTest extends KernelTestCase
{
    use PlantsRowsNamingAPerson;
    use ResolvesContainerServices;
    use SeatsAnOrganization;

    private const string FIRST = FixedTenantContext::ORGANIZATION_ID;

    private const string SECOND = FixedTenantContext::OTHER_ORGANIZATION_ID;

    private Connection $connection;

    private string $person;

    #[Override]
    protected function setUp(): void
    {
        self::bootKernel();
        $this->connection = $this->service(Connection::class);
        $this->emptyPeople();
        $this->person = Uuid::generate();
        $this->plantAccount($this->person);

        foreach ([self::FIRST, self::SECOND] as $organizationId) {
            $this->seatMember($this->person, $organizationId, [Role::VIEWER->value]);
            $this->plantRowsNaming($this->person, $organizationId);
        }

        $this->service(ScopedTenantContext::class)->reset();
    }

    protected function tearDown(): void
    {
        $this->emptyPeople();
        parent::tearDown();
    }

    #[Test]
    public function aLateRowOfTheOrganizationTheyLeftIsSweptAndNoneOfTheOther(): void
    {
        $this->removeFromTheFirst();
        $this->plantAuditRow($this->person, self::FIRST);
        $this->plantEvent($this->person, self::FIRST);
        $before = $this->rowsOutside(self::FIRST);

        $this->assertSame(2, $this->service(ResweepErasedSubjects::class)->resweep());

        $this->assertSame([], $this->tablesNaming($this->person, self::FIRST));
        $this->assertSame($before, $this->rowsOutside(self::FIRST));
        $this->assertSame(
            [self::FIRST],
            $this->owner()->fetchFirstColumn(
                "SELECT organization_id FROM audit_log WHERE metadata->>'resweep' = 'true'",
            ),
        );
    }

    /** Signing in, and every other organization, waits for the row of the person: a tick with nothing to do leaves it. */
    #[Test]
    public function aSweepThatFindsNothingWaitsForNobody(): void
    {
        $this->removeFromTheFirst();
        $holder = $this->holdThePerson();
        // A wait with no bound of its own would hang the suite instead of failing it.
        $this->connection->executeStatement("SET lock_timeout = '8s'");

        try {
            $this->assertSame(0, $this->service(ResweepErasedSubjects::class)->resweep());
            $this->assertSame([self::FIRST], $this->scheduled());

            $this->plantAuditRow($this->person, self::FIRST);
            $this->service(ResweepErasedSubjects::class)->resweep();
            $this->fail('It rewrote the rows of somebody it did not hold.');
        } catch (ErasureResweepIncomplete $incomplete) {
            $this->assertStringContainsString(TimeRanOut::class, $incomplete->getMessage());
            $this->assertSame(['audit_log'], $this->tablesNaming($this->person, self::FIRST));
        } finally {
            $this->connection->executeStatement('RESET lock_timeout');
            $holder->rollBack();
            $holder->close();
        }
    }

    #[Test]
    public function whoIsBackThereIsNotSweptAndTheirScheduleIsForgotten(): void
    {
        $this->removeFromTheFirst();
        $this->seatMember($this->person, self::FIRST, [Role::VIEWER->value]);
        $this->assertNothingIsSweptAndTheScheduleIsForgotten();
    }

    #[Test]
    public function whoWasInvitedThereAgainIsNotSweptEither(): void
    {
        $this->removeFromTheFirst();
        $this->plantInvitation($this->person, self::FIRST);
        $this->assertNothingIsSweptAndTheScheduleIsForgotten();
    }

    /** One row for each reach: a second removal restarts the window of the first and leaves the account's own alone. */
    #[Test]
    public function eachReachIsScheduledOnceAndForgottenOnItsOwn(): void
    {
        $this->removeFromTheFirst();
        $this->plantAuditRow($this->person, self::FIRST);
        $this->removeFromTheFirst();
        $this->assertSame([self::FIRST], $this->scheduled());

        $this->service(OrganizationScope::class)->within(
            self::SECOND,
            fn () => $this->service(RemoveFromOrganization::class)->run($this->person),
        );
        $this->assertSame([self::FIRST, null], $this->scheduled());

        $this->owner()->executeStatement(
            'UPDATE identity_erasure_resweep SET created_at = ? WHERE organization_id IS NOT NULL',
            [SystemClock::now()->modify('-2 hours')->format('Y-m-d H:i:s')],
        );
        $this->service(ResweepErasedSubjects::class)->resweep();
        $this->assertSame([null], $this->scheduled());
    }

    #[Test]
    public function aRowLeftBehindIsReportedUnderItsOrganizationAndTheCommandRepairsIt(): void
    {
        $this->removeFromTheFirst();
        $this->assertSame([Command::SUCCESS, ''], $this->reconcile());

        $this->plantRowsNaming($this->person, self::FIRST);
        // An invitation gives the organization a reason to name them, so it is no stray while it stands.
        $this->owner()->executeStatement('DELETE FROM iam_invitation WHERE organization_id = ?', [self::FIRST]);

        $strays = $this->service(ReconcilePeopleOfOrganizations::class)->strays();
        $this->assertSame([self::FIRST], \array_keys($strays->byOrganization));
        // The sources of the documents, the custody, the upload and the owed alert, and the trail's two axes.
        $this->assertSame(6, $strays->total());
        $this->assertTrue($this->service(ReconcileErasedSubjectReferences::class)->unreconciledReferences()->isEmpty());

        [$exit, $display] = $this->reconcile();
        $this->assertSame(Command::FAILURE, $exit);
        $this->assertStringContainsString($this->person, $display);
        $this->assertStringContainsString('identity:membership:remove', $display);

        $before = $this->rowsOutside(self::FIRST);
        $this->assertSame(Command::SUCCESS, $this->remove($this->person, self::FIRST));
        $this->assertSame([], $this->tablesNaming($this->person, self::FIRST));
        $this->assertSame($before, $this->rowsOutside(self::FIRST));
        $this->assertSame([Command::SUCCESS, ''], $this->reconcile());
    }

    /**
     * @param class-string<OrganizationPersonReferenceSource> $source
     */
    #[Test]
    #[DataProvider('provideASourceAnswersForTheOrganizationItIsAskedAboutCases')]
    public function aSourceAnswersForTheOrganizationItIsAskedAbout(string $source): void
    {
        $theirs = Uuid::generate();
        $this->plantAccount($theirs);
        $this->plantRowsNaming($theirs, self::SECOND);
        $this->plantSession($theirs, self::SECOND);
        $this->plantSession($this->person, self::FIRST);

        $sut = new $source($this->owner());

        $this->assertSame([$this->person], $sut->retainedPersonIdsIn(self::FIRST));
        $this->assertContains($theirs, $sut->retainedPersonIdsIn(self::SECOND));
        $this->assertSame([], $sut->retainedPersonIdsIn(Uuid::generate()));
    }

    /** @return iterable<string, array{class-string<OrganizationPersonReferenceSource>}> */
    public static function provideASourceAnswersForTheOrganizationItIsAskedAboutCases(): iterable
    {
        yield 'the custody' => [DbalDocumentCustodyActorPersonReferences::class];
        yield 'the uploader' => [DbalDocumentUploaderPersonReferences::class];
        yield 'the invitation' => [DbalInvitationPersonReferences::class];
        yield 'the owed alert' => [DbalOwedAdministratorAlertPersonReferences::class];
        yield 'the session' => [DbalSessionPersonReferences::class];
        yield 'the upload' => [DbalUploadIntentActorPersonReferences::class];
    }

    /** The members of an organization, and whoever it invited, are no strays: the control would cry every day. */
    #[Test]
    public function whomAnOrganizationHasIsNoStray(): void
    {
        $invited = Uuid::generate();
        $this->plantAccount($invited);
        $this->plantRowsNaming($invited, self::FIRST);

        $this->assertFalse($this->service(ReconcilePeopleOfOrganizations::class)->strays()->found());
    }

    #[Test]
    public function theCommandRefusesWhateverItWouldNotDo(): void
    {
        $administrator = Uuid::generate();
        $this->plantAccount($administrator);
        $this->seatMember($administrator, self::FIRST, [Role::ADMIN->value]);
        $ofNone = Uuid::generate();
        $this->plantAccount($ofNone);
        $before = $this->rowsOutside(null, ['audit_log']);

        $this->assertNotSame(Command::SUCCESS, $this->remove($this->person, null), 'no organization was named');
        $this->assertSame(Command::INVALID, $this->remove('nobody', self::FIRST), 'no account was named');
        $this->assertSame(Command::INVALID, $this->remove($administrator, self::FIRST), 'an administrator went');
        $this->assertSame(Command::INVALID, $this->remove(Uuid::generate(), self::FIRST), 'nobody was removed');
        $this->assertSame(Command::INVALID, $this->remove($ofNone, self::FIRST), 'an account of nobody was erased');
        $this->assertNotSame(Command::SUCCESS, $this->remove($this->person, Uuid::generate()));
        $this->assertSame(Command::SUCCESS, $this->remove($this->person, self::FIRST, ['--dry-run' => true]));

        $this->assertSame($before, $this->rowsOutside(null, ['audit_log']));
    }

    #[Test]
    public function theOperatorIsAskedAndIsToldWhatHappened(): void
    {
        [$exit, $said] = $this->ask('no');
        $this->assertSame(Command::SUCCESS, $exit);
        $this->assertStringContainsString('nothing was removed', $said);
        $this->assertStringContainsString('their account is erased too', $said);
        $this->assertContains('membership', $this->tablesNaming($this->person, self::FIRST));

        [$exit, $said] = $this->ask('yes');
        $this->assertSame(Command::SUCCESS, $exit);
        $this->assertStringContainsString('The person was removed', $said);
        $this->assertSame([], $this->tablesNaming($this->person, self::FIRST));
    }

    #[Test]
    public function aRemovalThatFailsIsSaidToBeUndone(): void
    {
        $failing = $this->createStub(ErasureResweepRepository::class);
        $failing->method('save')->willThrowException(new RuntimeException('the disk is full'));
        self::getContainer()->set(ErasureResweepRepository::class, $failing);
        $before = $this->rowsOutside(null);

        [$exit, $said] = $this->ask('yes');

        $this->assertSame(Command::FAILURE, $exit);
        $this->assertStringContainsString('failed and was undone', $said);
        $this->assertSame($before, $this->rowsOutside(null));
    }

    /** With nothing to end and nothing to rewrite there was no removal, so nothing says there was one. */
    #[Test]
    public function theCommandRefusesAPersonTheOrganizationHoldsNothingOf(): void
    {
        $third = Uuid::generate();
        $this->seatOrganization($third);
        $before = $this->rowsOutside(null);

        $this->assertSame(Command::INVALID, $this->remove($this->person, $third), 'an organization they never were of');
        $this->assertSame($before, $this->rowsOutside(null));

        $this->assertSame(Command::SUCCESS, $this->remove($this->person, self::FIRST));
        $before = $this->rowsOutside(null);
        $this->assertSame(Command::INVALID, $this->remove($this->person, self::FIRST), 'a second run');
        $this->assertSame($before, $this->rowsOutside(null));
    }

    private function holdThePerson(): Connection
    {
        $holder = OwnerConnection::openBeside($this->connection);
        $holder->beginTransaction();
        $holder->fetchOne('SELECT id FROM identity_user WHERE id = ? FOR UPDATE', [$this->person]);

        return $holder;
    }

    /**
     * @return array{int, string}
     */
    private function ask(string $answer): array
    {
        $console = $this->console();
        $console->setInputs([$answer]);
        $exit = $console->run([
            'command' => 'identity:membership:remove',
            'userId' => $this->person,
            '--organization' => self::FIRST,
        ], ['interactive' => true]);

        return [$exit, (string) \preg_replace('/\s+/', ' ', $console->getDisplay())];
    }

    private function removeFromTheFirst(): void
    {
        $this->service(OrganizationScope::class)->within(
            self::FIRST,
            fn () => $this->service(RemoveFromOrganization::class)->run($this->person),
        );
    }

    private function assertNothingIsSweptAndTheScheduleIsForgotten(): void
    {
        $this->plantAuditRow($this->person, self::FIRST);
        $naming = $this->tablesNaming($this->person, self::FIRST);

        $this->assertSame(0, $this->service(ResweepErasedSubjects::class)->resweep());

        $this->assertSame($naming, $this->tablesNaming($this->person, self::FIRST));
        $this->assertContains('audit_log', $naming);
        $this->assertSame([], $this->scheduled());
    }

    /**
     * @return list<mixed> the organization of each schedule
     */
    private function scheduled(): array
    {
        return $this->owner()->fetchFirstColumn(
            'SELECT organization_id FROM identity_erasure_resweep WHERE subject_id = ? ORDER BY organization_id',
            [$this->person],
        );
    }

    /**
     * @param array<string, bool> $options
     */
    private function remove(string $personId, ?string $organizationId, array $options = ['--force' => true]): int
    {
        return $this->console()->run([
            'command' => 'identity:membership:remove',
            'userId' => $personId,
            ...$options,
            ...(null === $organizationId ? [] : ['--organization' => $organizationId]),
        ], ['interactive' => false]);
    }

    /**
     * @return array{int, string} the exit code, and what was said when it is not clean
     */
    private function reconcile(): array
    {
        $console = $this->console();
        $exit = $console->run(['command' => 'identity:gdpr:reconcile-subject-references']);

        return [$exit, Command::SUCCESS === $exit ? '' : $console->getDisplay()];
    }

    private function console(): ApplicationTester
    {
        $kernel = self::$kernel;
        $this->assertInstanceOf(\Symfony\Component\HttpKernel\KernelInterface::class, $kernel);
        $application = new Application($kernel);
        $application->setAutoExit(false);

        return new ApplicationTester($application);
    }

    private function owner(): Connection
    {
        return OwnerConnection::beside($this->connection);
    }
}
