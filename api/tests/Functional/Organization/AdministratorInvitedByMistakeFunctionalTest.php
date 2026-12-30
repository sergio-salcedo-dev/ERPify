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
use Erpify\Shared\Access\Domain\Role;
use Erpify\Shared\Uuid\Domain\Uuid;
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
        $this->organizationId = SettledProvisioning::over(self::getContainer())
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
     * @param array<string, bool|string> $arguments the organization is the one of the test unless they name another
     *
     * @return array{int, string} the exit code, and what was said on either output
     */
    private function type(string $command, array $arguments): array
    {
        $application = new Application(self::$kernel ?? self::bootKernel());
        $application->setAutoExit(false);
        $console = new ApplicationTester($application);
        $exit = $console->run(
            ['command' => $command, '--organization' => $this->organizationId, ...$arguments],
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
