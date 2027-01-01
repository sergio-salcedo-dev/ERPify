<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Organization;

use Doctrine\DBAL\Connection;
use Erpify\Iam\Identity\Application\ChangeUserRoles;
use Erpify\Iam\Identity\Domain\HashedPassword;
use Erpify\Iam\Identity\Infrastructure\Cli\DemoteAdministratorCommand;
use Erpify\Iam\Invitation\Application\AcceptanceProof;
use Erpify\Iam\Invitation\Application\AcceptInvitation;
use Erpify\Iam\Invitation\Application\SendInvitation;
use Erpify\Organization\Organization\Application\ProvisionOrganization;
use Erpify\Shared\Access\Domain\Role;
use Erpify\Shared\Uuid\Domain\Uuid;
use Erpify\Tests\Functional\LosesTheConnectionAtCommit;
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
 * An address with a mistake in it reached a stranger, who accepted: the only administrator is the wrong person, and the
 * host is the one place left to put it right from.
 *
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects") the way out crosses the three contexts the way in did
 */
#[CoversClass(DemoteAdministratorCommand::class)]
#[CoversClass(ChangeUserRoles::class)]
final class AdministratorInvitedByMistakeFunctionalTest extends KernelTestCase
{
    use LosesTheConnectionAtCommit;
    use ResolvesContainerServices;
    use SeatsAnOrganization;

    private Connection $owner;

    private string $organizationId;

    private string $stranger;

    #[Override]
    protected function setUp(): void
    {
        self::bootKernel();
        $this->owner = OwnerConnection::beside($this->service(Connection::class));
        $this->empty();
        $this->seatOrganization();
        $this->organizationId = $this->service(ProvisionOrganization::class)
            ->provision('Other Corp', 'strangr@erpify.test')->id
        ;
        $this->enterOrganization($this->organizationId);
        $this->owner->executeStatement('DELETE FROM iam_invitation');
        $this->stranger = $this->join('strangr@erpify.test', Role::ADMIN);
    }

    protected function tearDown(): void
    {
        $this->empty();
        parent::tearDown();
    }

    #[Test]
    public function theHostGivesItTheRightAdministratorAndTakesTheStrangerOut(): void
    {
        $alone = $this->demote($this->stranger);
        $this->assertSame(Command::INVALID, $alone[0], $alone[1]);
        $this->assertStringContainsString('organization:administrator:create', $alone[1]);
        $this->assertSame([$this->stranger], $this->administrators());
        $this->assertSame(Command::INVALID, $this->remove($this->stranger), 'an administrator is not removed');

        $created = $this->type('organization:administrator:create', [
            'email' => 'right@erpify.test',
            'password' => 'a-valid-password',
        ]);
        $this->assertSame(Command::SUCCESS, $created[0], $created[1]);
        $right = $this->owner->fetchOne("SELECT id FROM identity_user WHERE email = 'right@erpify.test'");

        [$exit, $said] = $this->demote($this->stranger);
        $this->assertSame(Command::SUCCESS, $exit, $said);
        $this->assertStringContainsString('VIEWER', $said);
        $this->assertStringNotContainsString('@', $said);
        $this->assertSame([$right], $this->administrators());
        $this->assertSame(
            [['system', '{"new_roles": ["VIEWER"], "previous_roles": ["ADMIN"]}']],
            $this->owner->fetchAllNumeric(
                "SELECT actor_type, metadata FROM audit_log WHERE action = 'USER_ROLES_CHANGED' "
                . 'AND resource_id = ? AND organization_id = ?',
                [$this->stranger, $this->organizationId],
            ),
        );

        $this->assertSame(Command::SUCCESS, $this->remove($this->stranger));
        $this->assertSame([$right], $this->owner->fetchFirstColumn('SELECT user_id FROM membership'));
        $this->assertSame([$right], $this->owner->fetchFirstColumn('SELECT id FROM identity_user'));
    }

    /** What else the person does here is not what is being taken away, and nor is anything of another organization. */
    #[Test]
    public function thePersonKeepsTheirOtherRolesAndWhatTheyAreElsewhere(): void
    {
        $this->join('another@erpify.test', Role::ADMIN);
        $both = $this->join('both@erpify.test', Role::ADMIN, Role::AUDIT_READER);
        $this->seatMember($both, roleValues: [Role::ADMIN->value]);
        $here = $this->plantASession($both, $this->organizationId);
        $elsewhere = $this->plantASession($both, $this->seatOrganization());

        [$exit, $said] = $this->demote($both);

        $this->assertSame(Command::SUCCESS, $exit, $said);
        $this->assertStringContainsString('AUDIT_READER', $said);
        $this->assertStringNotContainsString('VIEWER', $said);
        $this->assertSame(
            [[$this->seatOrganization(), '["ADMIN"]'], [$this->organizationId, '["AUDIT_READER"]']],
            $this->owner->fetchAllNumeric(
                'SELECT organization_id, roles FROM membership WHERE user_id = ? ORDER BY roles::text',
                [$both],
            ),
        );
        $this->assertSame(
            [$here => 'REVOKED', $elsewhere => 'ACTIVE'],
            $this->owner->fetchAllKeyValue('SELECT id, status FROM iam_session ORDER BY status DESC'),
        );
    }

    #[Test]
    public function whateverThereIsNobodyToDemoteInIsRefusedAndNothingIsRecorded(): void
    {
        $editor = $this->join('editor@erpify.test', Role::EDITOR);
        $before = $this->owner->fetchAllNumeric('SELECT id FROM audit_log ORDER BY id');

        foreach (
            [
                [$editor, $this->organizationId, 'not an administrator'],
                [Uuid::generate(), $this->organizationId, 'User not found.'],
                [$this->stranger, $this->seatOrganization(), 'not a member'],
                ['strangr@erpify.test', $this->organizationId, 'Nothing was changed'],
            ] as [$who, $organizationId, $reason]
        ) {
            [$exit, $said] = $this->type('identity:membership:demote', [
                'userId' => $who,
                '--organization' => $organizationId,
                '--quiet' => true,
            ]);
            $this->assertSame(Command::INVALID, $exit, $said);
            $this->assertStringContainsString($reason, $said);
        }

        $this->assertSame($before, $this->owner->fetchAllNumeric('SELECT id FROM audit_log ORDER BY id'));
        $this->assertSame([$this->stranger], $this->administrators());
    }

    /** There is one organization here, which the console would take for the one meant. */
    #[Test]
    public function theOrganizationIsAlwaysNamed(): void
    {
        $this->owner->executeStatement('DELETE FROM organization WHERE id <> ?', [$this->organizationId]);

        [$exit, $said] = $this->type('identity:membership:demote', [
            'userId' => $this->stranger,
            '--organization' => null,
        ]);

        $this->assertSame(Command::INVALID, $exit, $said);
        $this->assertStringContainsString('Name the account and its organization', $said);
        $this->assertSame([$this->stranger], $this->administrators());
    }

    #[Test]
    public function whatFailsHalfWayIsUndoneAndSaidToHaveFailed(): void
    {
        $this->join('another@erpify.test', Role::ADMIN);

        // The second is a deadlock, which another run may well get past.
        foreach (['P0001', '40P01'] as $state) {
            [$exit, $said] = $this->demoteWhileNoRowIsUpdatedIn('membership', $state);

            $this->assertSame(Command::FAILURE, $exit, $said);
            $this->assertStringContainsString('It failed and nothing was changed', $said);
            $this->assertContains($this->stranger, $this->administrators());
        }
    }

    #[Test]
    public function aConnectionLostWhileItCommitsIsNotSaidToHaveChangedNothing(): void
    {
        $this->join('another@erpify.test', Role::ADMIN);

        [$exit, $said] = $this->losingTheConnectionAtTheCommitOf(
            $this->owner,
            'UPDATE ON membership',
            fn (): array => $this->demote($this->stranger),
        );

        $this->assertSame(Command::FAILURE, $exit, $said);
        $this->assertStringContainsString('may no longer be an administrator', $said);
        $this->assertStringNotContainsString('nothing was changed', $said);
    }

    /** Until they are demoted they can act, and the first thing they may do is to take the new one's place back. */
    #[Test]
    public function aStrangerWhoDemotesTheNewAdministratorFirstOnlyMakesItStartAgain(): void
    {
        $this->createAdministrator('first@erpify.test');
        $first = $this->owner->fetchOne("SELECT id FROM identity_user WHERE email = 'first@erpify.test'");
        $this->assertIsString($first);
        $this->enterOrganization($this->organizationId);
        $this->service(ChangeUserRoles::class)->run($first, Role::VIEWER);

        [$exit, $said] = $this->demote($this->stranger);
        $this->assertSame(Command::INVALID, $exit, $said);
        $this->assertStringContainsString('organization:administrator:create', $said);

        $this->createAdministrator('second@erpify.test');
        $this->assertSame(Command::SUCCESS, $this->demote($this->stranger)[0]);
        $this->assertSame(Command::SUCCESS, $this->remove($this->stranger));
        $this->assertSame(
            $this->owner->fetchFirstColumn("SELECT id FROM identity_user WHERE email = 'second@erpify.test'"),
            $this->administrators(),
        );
    }

    private function createAdministrator(string $address): void
    {
        [$exit, $said] = $this->type(
            'organization:administrator:create',
            ['email' => $address, 'password' => 'a-password-to-hand-over'],
        );
        $this->assertSame(Command::SUCCESS, $exit, $said);
    }

    /** Every request reads the roles again, so the administration is over even where the session is not. */
    #[Test]
    public function aSessionThatCouldNotBeEndedIsNotSaidToHaveBeen(): void
    {
        $right = $this->join('another@erpify.test', Role::ADMIN);
        $this->plantASession($this->stranger, $this->organizationId);

        [$exit, $said] = $this->demoteWhileNoRowIsUpdatedIn('iam_session');

        $this->assertSame(Command::SUCCESS, $exit, $said);
        $this->assertStringContainsString('no longer administers that organization, whatever session', $said);
        $this->assertStringNotContainsString('ended', $said);
        $this->assertSame([$right], $this->administrators());
        $this->assertSame(['ACTIVE'], $this->owner->fetchFirstColumn('SELECT status FROM iam_session'));
    }

    /**
     * @param 'iam_session'|'membership' $table
     *
     * @return array{int, string}
     */
    private function demoteWhileNoRowIsUpdatedIn(string $table, string $state = 'P0001'): array
    {
        $this->owner->executeStatement(\sprintf(<<<'SQL'
            CREATE FUNCTION fail_the_update() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN RAISE EXCEPTION 'no row is updated' USING ERRCODE = '%s'; END $$
            SQL, $state));
        $this->owner->executeStatement(\sprintf(
            'CREATE TRIGGER fails_the_update BEFORE UPDATE ON %s FOR EACH ROW EXECUTE FUNCTION fail_the_update()',
            $table,
        ));

        try {
            return $this->demote($this->stranger);
        } finally {
            $this->owner->executeStatement('DROP FUNCTION fail_the_update() CASCADE');
        }
    }

    /**
     * @return array{int, string}
     */
    private function demote(string $userId): array
    {
        return $this->type('identity:membership:demote', ['userId' => $userId]);
    }

    private function remove(string $userId): int
    {
        return $this->type('identity:membership:remove', ['userId' => $userId, '--force' => true])[0];
    }

    /**
     * @param array<string, bool|string|null> $arguments the organization is the one of the test unless they name
     *                                                   another, or none
     *
     * @return array{int, string} the exit code, and what was said on either output
     */
    private function type(string $command, array $arguments): array
    {
        $application = new Application(self::$kernel ?? self::bootKernel());
        $application->setAutoExit(false);
        $console = new ApplicationTester($application);
        $exit = $console->run(
            \array_filter(
                ['command' => $command, '--organization' => $this->organizationId, ...$arguments],
                static fn (bool|string|null $value): bool => null !== $value,
            ),
            ['interactive' => false, 'capture_stderr_separately' => true],
        );

        return [
            $exit,
            (string) \preg_replace('/\s+/', ' ', $console->getDisplay() . $console->getErrorOutput()),
        ];
    }

    private function join(string $address, Role ...$roles): string
    {
        $this->enterOrganization($this->organizationId);
        $token = $this->service(SendInvitation::class)->invite($address, ...$roles)->acceptToken;
        $this->service(AcceptInvitation::class)->accept($token, AcceptanceProof::withNewPassword(
            static fn (): HashedPassword => HashedPassword::fromHash('chosen'),
        ));
        $id = $this->owner->fetchOne('SELECT id FROM identity_user WHERE email = ?', [$address]);
        $this->assertIsString($id);

        return $id;
    }

    private function plantASession(string $userId, string $organizationId): string
    {
        $id = Uuid::generate();
        $this->owner->executeStatement(
            'INSERT INTO iam_session (id, user_id, organization_id, status, expires_at, device, created_at, '
            . "updated_at) VALUES (?, ?, ?, 'ACTIVE', '2099-01-01', 'A browser', now(), now())",
            [$id, $userId, $organizationId],
        );

        return $id;
    }

    /**
     * @return list<mixed>
     */
    private function administrators(): array
    {
        return $this->owner->fetchFirstColumn(
            "SELECT user_id FROM membership WHERE organization_id = ? AND jsonb_exists(roles::jsonb, 'ADMIN')",
            [$this->organizationId],
        );
    }

    private function empty(): void
    {
        $this->owner->executeStatement(
            'TRUNCATE iam_invitation, iam_session, membership, organization, identity_user, event_store, audit_log, '
            . 'identity_erasure_resweep CASCADE',
        );
    }
}
