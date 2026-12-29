<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Iam\Identity;

use Doctrine\DBAL\Connection;
use Erpify\Iam\Identity\Application\LeaveOrganization;
use Erpify\Iam\Identity\Application\ReconcileErasedSubjectReferences;
use Erpify\Iam\Identity\Application\ReconcilePeopleOfOrganizations;
use Erpify\Iam\Identity\Application\RemoveFromOrganization;
use Erpify\Iam\Identity\Application\ResweepErasedSubjects;
use Erpify\Iam\Identity\Application\ReturnedSubjects;
use Erpify\Iam\Identity\Infrastructure\Cli\RemoveMembershipCommand;
use Erpify\Iam\Identity\Infrastructure\Persistence\Doctrine\DbalPeopleOfEveryOrganization;
use Erpify\Iam\Identity\Infrastructure\Persistence\Doctrine\DoctrineErasureResweepRepository;
use Erpify\Iam\Invitation\Application\OrganizationInvitations;
use Erpify\Shared\Access\Domain\Role;
use Erpify\Shared\Clock\Domain\SystemClock;
use Erpify\Shared\Tenancy\Application\OrganizationScope;
use Erpify\Shared\Tenancy\Infrastructure\ScopedTenantContext;
use Erpify\Shared\Uuid\Domain\Uuid;
use Erpify\Tests\Double\Tenancy\FixedTenantContext;
use Erpify\Tests\Functional\ResolvesContainerServices;
use Erpify\Tests\Functional\SeatsAnOrganization;
use Erpify\Tests\Support\Database\OwnerConnection;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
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
 */
#[CoversClass(LeaveOrganization::class)]
#[CoversClass(ResweepErasedSubjects::class)]
#[CoversClass(ReturnedSubjects::class)]
#[CoversClass(OrganizationInvitations::class)]
#[CoversClass(DoctrineErasureResweepRepository::class)]
#[CoversClass(ReconcilePeopleOfOrganizations::class)]
#[CoversClass(DbalPeopleOfEveryOrganization::class)]
#[CoversClass(RemoveMembershipCommand::class)]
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
        // The sources of the documents, the custody, the upload, the owed alert, and the trail's resource axis.
        $this->assertSame(5, $strays->total());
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
