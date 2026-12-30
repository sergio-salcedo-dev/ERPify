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
use Erpify\Iam\Identity\Infrastructure\Cli\ReconcileErasedSubjectReferencesCommand;
use Erpify\Iam\Identity\Infrastructure\Persistence\Doctrine\DbalOwedAdministratorAlertPersonReferences;
use Erpify\Iam\Identity\Infrastructure\Persistence\Doctrine\DbalPeopleOfEveryOrganization;
use Erpify\Iam\Identity\Infrastructure\Persistence\Doctrine\DoctrineErasureResweepRepository;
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
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;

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
#[CoversClass(DoctrineErasureResweepRepository::class)]
#[CoversClass(ReconcilePeopleOfOrganizations::class)]
#[CoversClass(DbalPeopleOfEveryOrganization::class)]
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
    use RemovesByTheConsole;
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

    /** Whoever holds a late row stops the sweep of that person for a while, and never the tick. */
    #[Test]
    public function aLateRowSomebodyHoldsDoesNotStopTheSweepOfTheNext(): void
    {
        $this->removeFromTheFirst();
        $this->plantAuditRow($this->person, self::FIRST);
        $next = Uuid::generate();
        $this->plantAccount($next);
        $this->seatMember($next, self::FIRST, [Role::VIEWER->value]);
        $this->seatMember($next, self::SECOND, [Role::VIEWER->value]);
        $this->service(OrganizationScope::class)->within(
            self::FIRST,
            fn () => $this->service(RemoveFromOrganization::class)->run($next),
        );
        $this->plantAuditRow($next, self::FIRST);
        $holder = OwnerConnection::openBeside($this->connection);
        $holder->beginTransaction();
        $held = $holder->fetchFirstColumn(
            'SELECT id FROM audit_log WHERE actor_id = :person OR resource_id = :person FOR UPDATE',
            ['person' => $this->person],
        );
        // A wait with no bound of its own would hang the suite instead of failing it.
        $this->connection->executeStatement("SET lock_timeout = '8s'");

        try {
            $this->service(ResweepErasedSubjects::class)->resweep();
            $this->fail('It rewrote a row somebody else held.');
        } catch (ErasureResweepIncomplete $incomplete) {
            $this->assertStringContainsString(TimeRanOut::class, $incomplete->getMessage());
        } finally {
            $this->connection->executeStatement('RESET lock_timeout');
            $holder->rollBack();
            $holder->close();
        }

        $this->assertNotSame([], $held);
        $this->assertSame(['audit_log'], $this->tablesNaming($this->person, self::FIRST));
        $this->assertSame([], $this->tablesNaming($next, self::FIRST));
    }

    #[Test]
    public function whoIsBackThereIsNotSweptAndTheirScheduleIsForgotten(): void
    {
        $this->removeFromTheFirst();
        $this->seatMember($this->person, self::FIRST, [Role::VIEWER->value]);
        $this->assertNothingIsSweptAndTheScheduleIsForgotten();
    }

    /** The invitation names nobody and is of after they left, so it stays and their rows are swept all the same. */
    #[Test]
    public function whoIsOnlyInvitedThereAgainIsSweptAndKeepsTheInvitation(): void
    {
        $this->removeFromTheFirst();
        $this->plantPendingInvitation($this->addressOf($this->person), self::FIRST);
        $this->plantAuditRow($this->person, self::FIRST);

        $this->assertSame(1, $this->service(ResweepErasedSubjects::class)->resweep());

        $this->assertSame([], $this->tablesNaming($this->person, self::FIRST));
        $this->assertSame([self::FIRST], $this->organizationsWaitingFor($this->addressOf($this->person)));
        $this->assertSame([self::FIRST], $this->scheduled());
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
        $strays = $this->service(ReconcilePeopleOfOrganizations::class)->strays();
        $this->assertSame([self::FIRST], \array_keys($strays->byOrganization));
        // The invitation, the document, its custody, the upload, the owed alert, and two of the trail.
        $this->assertSame(7, $strays->total());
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

    /** The members of an organization are no strays, or the control would cry every day. */
    #[Test]
    public function whomAnOrganizationHasIsNoStray(): void
    {
        $this->plantRowsNaming($this->person, self::FIRST);

        $this->assertFalse($this->service(ReconcilePeopleOfOrganizations::class)->strays()->found());
    }

    /**
     * What earlier versions made for an invitation nobody accepted. The trail of whoever invited them names them, they
     * are of no organization and nobody could remove them from one, so telling it would ask for a repair there is not.
     */
    #[Test]
    #[DataProvider('provideAnIdentityThatNeverHadACredentialIsNoStrayCases')]
    public function anIdentityThatNeverHadACredentialIsNoStray(string $status, bool $told): void
    {
        $invited = Uuid::generate();
        $this->plantAccount($invited);
        $this->owner()->executeStatement('UPDATE identity_user SET status = ? WHERE id = ?', [$status, $invited]);
        $this->plantAuditResourceRow($invited, self::FIRST);

        $this->assertSame($told, $this->service(ReconcilePeopleOfOrganizations::class)->strays()->found());
    }

    /** @return iterable<string, array{string, bool}> */
    public static function provideAnIdentityThatNeverHadACredentialIsNoStrayCases(): iterable
    {
        yield 'invited' => ['INVITED', false];
        yield 'withdrawn' => ['REVOKED', false];
        yield 'one who worked there' => ['ACTIVE', true];
        yield 'one who was let go' => ['DEACTIVATED', true];
    }

    private function holdThePerson(): Connection
    {
        $holder = OwnerConnection::openBeside($this->connection);
        $holder->beginTransaction();
        $holder->fetchOne('SELECT id FROM identity_user WHERE id = ? FOR UPDATE', [$this->person]);

        return $holder;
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
     * @return array{int, string} the exit code, and what was said when it is not clean
     */
    private function reconcile(): array
    {
        $console = $this->console();
        $exit = $console->run(['command' => 'identity:gdpr:reconcile-subject-references']);

        return [$exit, Command::SUCCESS === $exit ? '' : $console->getDisplay()];
    }

    private function owner(): Connection
    {
        return OwnerConnection::beside($this->connection);
    }
}
