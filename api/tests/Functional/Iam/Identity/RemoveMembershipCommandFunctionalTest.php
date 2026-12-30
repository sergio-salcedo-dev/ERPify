<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Iam\Identity;

use Doctrine\DBAL\Connection;
use Erpify\Iam\Identity\Application\LeaveOrganization;
use Erpify\Iam\Identity\Application\RemoveFromOrganization;
use Erpify\Iam\Identity\Domain\Repository\ErasureResweepRepository;
use Erpify\Iam\Identity\Infrastructure\Cli\RemoveMembershipCommand;
use Erpify\Shared\Access\Domain\Role;
use Erpify\Shared\Console\Infrastructure\ConfirmedErasureCommand;
use Erpify\Shared\Tenancy\Infrastructure\ScopedTenantContext;
use Erpify\Shared\Uuid\Domain\Uuid;
use Erpify\Tests\Double\Tenancy\FixedTenantContext;
use Erpify\Tests\Functional\ResolvesContainerServices;
use Erpify\Tests\Functional\SeatsAnOrganization;
use Erpify\Tests\Support\Database\OwnerConnection;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;

/**
 * The operator's command that removes somebody from an organization: what it refuses, what it asks and what it says.
 *
 * @internal
 *
 * @SuppressWarnings("PHPMD.UnusedPrivateMethod") the trait that plants the rows calls the connection of the owner
 */
#[CoversClass(RemoveMembershipCommand::class)]
#[CoversClass(ConfirmedErasureCommand::class)]
#[CoversClass(LeaveOrganization::class)]
#[CoversClass(RemoveFromOrganization::class)]
final class RemoveMembershipCommandFunctionalTest extends KernelTestCase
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

    /** The host acts for every organization, so the operator is told what an administrator is not. */
    #[Test]
    public function theOperatorIsToldWhichOfTheTwoEndsItWas(): void
    {
        [, $said] = $this->ask('yes', self::FIRST);
        $this->assertStringContainsString('Their account stays, because another organization has them', $said);
        $this->assertContains('membership', $this->tablesNaming($this->person, self::SECOND));

        [, $said] = $this->ask('yes', self::SECOND);
        $this->assertStringContainsString('No other organization had them, so their account was erased', $said);
        $this->assertFalse(
            $this->owner()->fetchOne('SELECT 1 FROM identity_user WHERE id = ?', [$this->person]),
        );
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

    /** A cron that runs it quietly would otherwise be left with an exit code and no reason. */
    #[Test]
    public function theCommandSaysWhyItRefusedUnderQuiet(): void
    {
        $console = $this->console();
        $exit = $console->run([
            'command' => 'identity:membership:remove',
            'userId' => Uuid::generate(),
            '--organization' => self::FIRST,
            '--force' => true,
            '--quiet' => true,
        ], ['interactive' => false, 'capture_stderr_separately' => true]);

        $this->assertSame(Command::INVALID, $exit);
        $this->assertSame('', $console->getDisplay());
        $this->assertStringContainsString('Nobody was removed', $console->getErrorOutput());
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

    /**
     * @return array{int, string}
     */
    private function ask(string $answer, string $organizationId = self::FIRST): array
    {
        $console = $this->console();
        $console->setInputs([$answer]);
        $exit = $console->run([
            'command' => 'identity:membership:remove',
            'userId' => $this->person,
            '--organization' => $organizationId,
        ], ['interactive' => true]);

        return [$exit, (string) \preg_replace('/\s+/', ' ', $console->getDisplay())];
    }

    private function owner(): Connection
    {
        return OwnerConnection::beside($this->connection);
    }
}
