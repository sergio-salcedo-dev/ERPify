<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Iam\Identity;

use Erpify\Iam\Identity\Infrastructure\Cli\SuspendMembershipCommand;
use Erpify\Shared\Access\Domain\Role;
use Erpify\Shared\Uuid\Domain\Uuid;
use Erpify\Tests\Functional\LosesTheConnectionAtCommit;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;

/**
 * @internal
 */
#[CoversClass(SuspendMembershipCommand::class)]
final class SuspendMembershipCommandFunctionalTest extends KernelTestCase
{
    use LosesTheConnectionAtCommit;
    use RunsTheOperatorsConsole;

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
    public function itSuspendsThemThereAndNowhereElse(): void
    {
        $session = $this->session($this->here);
        $other = $this->session($this->elsewhere);

        [$exit, $said] = $this->suspend($this->person, $this->here);

        $this->assertSame(Command::SUCCESS, $exit, $said);
        $this->assertStringNotContainsString('@', $said);
        $this->assertSame('SUSPENDED', $this->standing($this->here));
        $this->assertSame('ACTIVE', $this->standing($this->elsewhere));
        $this->assertSame(
            [$session => 'REVOKED', $other => 'ACTIVE'],
            $this->owner->fetchAllKeyValue('SELECT id, status FROM iam_session ORDER BY id'),
        );
        $this->assertSame(
            [['system', $this->here]],
            $this->owner->fetchAllNumeric(
                "SELECT actor_type, organization_id FROM audit_log WHERE action = 'USER_SUSPENDED' AND resource_id = ?",
                [$this->person],
            ),
        );
    }

    #[Test]
    public function whatCannotBeSuspendedIsRefusedAndNothingIsRecorded(): void
    {
        $administrator = $this->account('only@erpify.test');
        $this->seatMember($administrator, $this->here, [Role::ADMIN->value]);
        $this->assertSame(Command::SUCCESS, $this->suspend($this->person, $this->elsewhere)[0]);
        $before = $this->owner->fetchAllNumeric('SELECT id FROM audit_log ORDER BY id');

        foreach (
            [
                [$this->person, $this->elsewhere, 'Nothing was changed'],
                [$administrator, $this->here, 'organization:administrator:create'],
                [$administrator, $this->elsewhere, 'not a member'],
                [Uuid::generate(), $this->here, 'User not found.'],
                ['both@erpify.test', $this->here, 'Nothing was changed'],
            ] as [$who, $organizationId, $reason]
        ) {
            [$exit, $said] = $this->suspend($who, $organizationId);
            $this->assertSame(Command::INVALID, $exit, $said);
            $this->assertStringContainsString($reason, $said);
        }

        $this->assertSame($before, $this->owner->fetchAllNumeric('SELECT id FROM audit_log ORDER BY id'));
        $this->assertSame('ACTIVE', $this->standing($this->here));
    }

    /** There is one organization here, which the console would take for the one meant. */
    #[Test]
    public function theOrganizationIsAlwaysNamed(): void
    {
        $this->owner->executeStatement('DELETE FROM membership WHERE organization_id = ?', [$this->elsewhere]);
        $this->owner->executeStatement('DELETE FROM organization WHERE id = ?', [$this->elsewhere]);

        [$exit, $said] = $this->type('identity:membership:suspend', ['userId' => $this->person]);

        $this->assertSame(Command::INVALID, $exit, $said);
        $this->assertStringContainsString('Name the account and its organization', $said);
        $this->assertSame('ACTIVE', $this->standing($this->here));
    }

    #[Test]
    public function aConnectionLostWhileItCommitsIsNotSaidToHaveChangedNothing(): void
    {
        [$exit, $said] = $this->losingTheConnectionAtTheCommitOf(
            $this->owner,
            'UPDATE ON membership',
            fn (): array => $this->suspend($this->person, $this->here),
        );

        $this->assertSame(Command::FAILURE, $exit, $said);
        $this->assertStringContainsString('may be suspended', $said);
        $this->assertStringNotContainsString('nothing was changed', $said);
    }

    #[Test]
    public function aFailureThatIsUndoneIsSaidToHaveChangedNothing(): void
    {
        $this->owner->executeStatement(<<<'SQL'
            CREATE FUNCTION fail_the_update() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN RAISE EXCEPTION 'no row is updated'; END $$
            SQL);
        $this->owner->executeStatement(
            'CREATE TRIGGER fails_the_update BEFORE UPDATE ON membership '
            . 'FOR EACH ROW EXECUTE FUNCTION fail_the_update()',
        );

        try {
            [$exit, $said] = $this->suspend($this->person, $this->here);
        } finally {
            $this->owner->executeStatement('DROP FUNCTION fail_the_update() CASCADE');
        }

        $this->assertSame(Command::FAILURE, $exit, $said);
        $this->assertStringContainsString('It failed and nothing was changed', $said);
        $this->assertSame('ACTIVE', $this->standing($this->here));
    }

    /**
     * @return array{int, string} the exit code, and what was said on either output
     */
    private function suspend(string $userId, string $organizationId): array
    {
        return $this->type(
            'identity:membership:suspend',
            ['userId' => $userId, '--organization' => $organizationId],
        );
    }

    private function standing(string $organizationId): mixed
    {
        return $this->owner->fetchOne(
            'SELECT status FROM membership WHERE user_id = ? AND organization_id = ?',
            [$this->person, $organizationId],
        );
    }
}
