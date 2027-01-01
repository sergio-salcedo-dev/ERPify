<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Iam\Identity;

use Doctrine\DBAL\Connection;
use Erpify\Shared\Access\Domain\Role;
use Erpify\Shared\Uuid\Domain\Uuid;
use Erpify\Tests\Functional\ResolvesContainerServices;
use Erpify\Tests\Functional\SeatsAnOrganization;
use Erpify\Tests\Support\Database\OwnerConnection;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\ApplicationTester;

/**
 * One person in two organizations, and the console an operator acts on them with. The rows are read as the owner of the
 * tables, whom no policy hides them from.
 */
trait RunsTheOperatorsConsole
{
    use ResolvesContainerServices;
    use SeatsAnOrganization;

    private Connection $owner;

    private string $here;

    private string $elsewhere;

    private string $person;

    private function seatSomebodyOfTwoOrganizations(Role $role = Role::EDITOR): void
    {
        $this->owner = OwnerConnection::beside($this->service(Connection::class));
        $this->empty();
        $this->here = $this->seatOrganization();
        $this->elsewhere = $this->seatOrganization(Uuid::generate());
        $this->person = $this->account('both@erpify.test');
        $this->seatMember($this->person, $this->here, [$role->value]);
        $this->seatMember($this->person, $this->elsewhere, [$role->value]);
    }

    private function account(string $address, ?string $passwordHash = 'a-hash', string $status = 'ACTIVE'): string
    {
        $id = Uuid::generate();
        $this->owner->executeStatement(
            'INSERT INTO identity_user (id, email, password_hash, status, failed_attempts, created_at, updated_at) '
            . 'VALUES (?, ?, ?, ?, 0, now(), now())',
            [$id, $address, $passwordHash, $status],
        );

        return $id;
    }

    private function session(string $organizationId): string
    {
        $id = Uuid::generate();
        $this->owner->executeStatement(
            'INSERT INTO iam_session (id, user_id, organization_id, status, expires_at, device, created_at, '
            . "updated_at) VALUES (?, ?, ?, 'ACTIVE', '2099-01-01', 'A browser', now(), now())",
            [$id, $this->person, $organizationId],
        );

        return $id;
    }

    /**
     * @param array<string, bool|string> $arguments
     *
     * @return array{int, string} the exit code, and what was said on either output
     */
    private function type(string $command, array $arguments): array
    {
        $application = new Application(self::$kernel ?? self::bootKernel());
        $application->setAutoExit(false);

        $console = new ApplicationTester($application);
        $exit = $console->run(
            ['command' => $command, ...$arguments],
            ['interactive' => false, 'capture_stderr_separately' => true],
        );

        return [
            $exit,
            (string) \preg_replace('/\s+/', ' ', $console->getDisplay() . $console->getErrorOutput()),
        ];
    }

    private function empty(): void
    {
        $this->owner->executeStatement(
            'TRUNCATE iam_session, membership, organization, identity_user, identity_recovery_secret, '
            . 'identity_password_reset_token, event_store, audit_log CASCADE',
        );
    }
}
