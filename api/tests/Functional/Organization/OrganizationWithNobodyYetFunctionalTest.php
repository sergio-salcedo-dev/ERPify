<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Organization;

use DateInterval;
use Doctrine\DBAL\Connection;
use Erpify\Iam\Identity\Application\ChangeUserStatus;
use Erpify\Iam\Identity\Application\EraseSubjectByAddress;
use Erpify\Iam\Identity\Domain\Email;
use Erpify\Iam\Identity\Domain\Exception\LastActiveAdministratorProtected;
use Erpify\Iam\Identity\Domain\HashedPassword;
use Erpify\Iam\Invitation\Application\AcceptanceProof;
use Erpify\Iam\Invitation\Application\AcceptInvitation;
use Erpify\Iam\Invitation\Application\EndExpiredInvitations;
use Erpify\Iam\Invitation\Application\SendInvitation;
use Erpify\Organization\Organization\Application\ProvisionedOrganization;
use Erpify\Organization\Organization\Application\ProvisionOrganization;
use Erpify\Shared\Access\Domain\Role;
use Erpify\Shared\Clock\Domain\Clock as DomainClock;
use Erpify\Shared\Clock\Domain\SystemClock;
use Erpify\Tests\Functional\ResolvesContainerServices;
use Erpify\Tests\Functional\SeatsAnOrganization;
use Erpify\Tests\Support\Database\OwnerConnection;
use Erpify\Tests\Support\PHPUnit\FreezeSystemClockExtension;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * An organization between its creation and the day somebody accepts to administer it: what the rules about
 * administrators do meanwhile, and how it gets one when the first invitation comes to nothing.
 *
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects") the life of an invitation is of three contexts
 */
#[CoversClass(ProvisionOrganization::class)]
final class OrganizationWithNobodyYetFunctionalTest extends KernelTestCase
{
    use ResolvesContainerServices;
    use SeatsAnOrganization;

    private const string ADDRESS = 'first-admin@erpify.test';

    private Connection $owner;

    private ProvisionedOrganization $organization;

    #[Override]
    protected function setUp(): void
    {
        self::bootKernel();
        $this->owner = OwnerConnection::beside($this->service(Connection::class));
        $this->empty();
        $this->seatOrganization();
        $this->organization = SettledProvisioning::over(self::getContainer())->provision('Other Corp', self::ADDRESS);
    }

    protected function tearDown(): void
    {
        FreezeSystemClockExtension::pin();
        $this->empty();
        parent::tearDown();
    }

    #[Test]
    public function aLinkThatLapsedIsSentAgainAndGivesItItsAdministrator(): void
    {
        $this->afterwards('P10D');
        $this->assertSame(0, $this->service(EndExpiredInvitations::class)->end());

        $sent = $this->command('iam:invitation:resend', [
            'invitationId' => $this->organization->invitationId,
            '--show-token' => true,
        ]);
        $this->assertSame(Command::SUCCESS, $sent->getStatusCode(), $sent->getDisplay());

        $administrator = $this->accept($this->tokenIn($sent->getDisplay()));
        $this->assertSame([$administrator], $this->administrators());
    }

    /** A month after the link lapses nothing is left to send again, not even the address. */
    #[Test]
    public function onceTheInvitationEndedByItselfAnotherOneGivesItItsAdministrator(): void
    {
        $this->afterwards('P34D');
        $this->assertSame(1, $this->service(EndExpiredInvitations::class)->end());
        $this->assertSame(
            [['EXPIRED', null]],
            $this->owner->fetchAllNumeric('SELECT status, address FROM iam_invitation'),
        );

        $gone = $this->command('iam:invitation:resend', ['invitationId' => $this->organization->invitationId]);
        $this->assertSame(Command::FAILURE, $gone->getStatusCode());
        $this->assertStringContainsString(
            'Cannot transition an invitation from EXPIRED to SENT.',
            (string) \preg_replace('/\s+/', ' ', $gone->getDisplay()),
        );

        $again = $this->command('iam:invitation:create', [
            'email' => self::ADDRESS,
            'roles' => [Role::ADMIN->value],
            '--show-token' => true,
        ]);
        $this->assertSame(Command::SUCCESS, $again->getStatusCode(), $again->getDisplay());
        $this->assertSame([], $this->administrators());

        $administrator = $this->accept($this->tokenIn($again->getDisplay()));
        $this->assertSame([$administrator], $this->administrators());
    }

    /** The erasure of the address takes the row and not only its address, so the id names nothing any more. */
    #[Test]
    public function onceItsAddressIsErasedThereIsNoInvitationToSendAgain(): void
    {
        $this->service(EraseSubjectByAddress::class)->execute(Email::from(self::ADDRESS));

        $gone = $this->command('iam:invitation:resend', ['invitationId' => $this->organization->invitationId]);

        $this->assertSame(Command::FAILURE, $gone->getStatusCode());
        $this->assertStringContainsString(
            'No invitation was found for the given id.',
            (string) \preg_replace('/\s+/', ' ', $gone->getDisplay()),
        );
    }

    /** The host's own way in, for the very address that was invited, whose link then opens nothing. */
    #[Test]
    public function theInvitedAddressCanBeGivenAPasswordFromTheHostInstead(): void
    {
        $created = $this->command('organization:administrator:create', [
            'email' => self::ADDRESS,
            'password' => 'a-valid-password',
        ]);

        $this->assertSame(Command::SUCCESS, $created->getStatusCode(), $created->getDisplay());
        $this->assertStringContainsString('ended with it', $created->getDisplay());
        $this->assertSame($this->owner->fetchFirstColumn('SELECT id FROM identity_user'), $this->administrators());
        $this->assertFalse($this->owner->fetchOne("SELECT 1 FROM iam_invitation WHERE status = 'SENT'"));
    }

    /**
     * The rule keeps an organization from losing its last administrator. One that never had any loses none, so nothing
     * is held back in it, and from the first one on the rule holds.
     */
    #[Test]
    public function theRuleOfTheLastAdministratorStartsWithTheFirst(): void
    {
        $this->enterOrganization($this->organization->id);
        $editor = $this->accept($this->service(SendInvitation::class)
            ->invite('editor@erpify.test', Role::EDITOR)->acceptToken);
        $this->enterOrganization($this->organization->id);
        $status = $this->service(ChangeUserStatus::class);

        $status->suspend($editor);
        $status->reinstate($editor);

        $sent = $this->command('iam:invitation:resend', [
            'invitationId' => $this->organization->invitationId,
            '--show-token' => true,
        ]);
        $administrator = $this->accept($this->tokenIn($sent->getDisplay()));
        $this->enterOrganization($this->organization->id);

        $this->expectException(LastActiveAdministratorProtected::class);
        $status->suspend($administrator);
    }

    private function afterwards(string $interval): void
    {
        $then = SystemClock::now()->add(new DateInterval($interval));
        Clock::set(new MockClock($then));
        SystemClock::set($this->service(DomainClock::class));
    }

    /**
     * @param array<string, mixed> $arguments
     */
    private function command(string $name, array $arguments): CommandTester
    {
        $application = new Application(self::$kernel ?? self::bootKernel());
        $tester = new CommandTester($application->find($name));
        $this->enterOrganization($this->organization->id);
        $tester->execute($arguments);

        return $tester;
    }

    private function tokenIn(string $said): string
    {
        $this->assertSame(1, \preg_match('/^\s*([0-9a-f-]{36}\.\S+)\s*$/m', $said, $found), $said);

        return $found[1];
    }

    /** @return string who accepted */
    private function accept(string $token): string
    {
        $email = $this->service(AcceptInvitation::class)->accept($token, AcceptanceProof::withNewPassword(
            static fn (): HashedPassword => HashedPassword::fromHash('chosen-once'),
        ))->email;
        $id = $this->owner->fetchOne('SELECT id FROM identity_user WHERE email = ?', [$email]);
        $this->assertIsString($id);

        return $id;
    }

    /** @return list<mixed> */
    private function administrators(): array
    {
        return $this->owner->fetchFirstColumn(
            "SELECT m.user_id FROM membership m JOIN identity_user u ON u.id = m.user_id AND u.status = 'ACTIVE' "
            . "WHERE m.organization_id = ? AND m.status = 'ACTIVE' AND m.roles::jsonb @> '[\"ADMIN\"]'",
            [$this->organization->id],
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
