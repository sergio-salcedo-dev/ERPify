<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Organization;

use Doctrine\DBAL\Connection;
use Erpify\Organization\Organization\Application\FirstAdministrator;
use Erpify\Organization\Organization\Infrastructure\Cli\ProvisionOrganizationCommand;
use Erpify\Shared\Persistence\Infrastructure\Migration\PendingMigrations;
use Erpify\Tests\Support\Database\OwnerConnection;
use Override;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Runs `organization:provision` over an installation with nobody in it, and reads what it left. The host class brings
 * the services of the container.
 */
trait ProvisionsFromTheConsole
{
    private const string ADDRESS = 'first-admin@erpify.test';

    private Connection $owner;

    #[Override]
    protected function setUp(): void
    {
        self::bootKernel();
        $this->owner = OwnerConnection::beside($this->service(Connection::class));
        $this->empty();
    }

    protected function tearDown(): void
    {
        $this->empty();
        parent::tearDown();
    }

    private function resendOfTheInvitation(): string
    {
        $line = $this->owner->fetchOne(
            "SELECT 'iam:invitation:resend ' || id || ' --organization=' || organization_id FROM iam_invitation",
        );
        $this->assertIsString($line);

        return "\n" . $line . "\n";
    }

    private function tester(?FirstAdministrator $firstAdministrator = null): CommandTester
    {
        return new CommandTester(new ProvisionOrganizationCommand(
            ProvisioningWith::replaced(self::getContainer(), firstAdministrator: $firstAdministrator),
            $this->service(PendingMigrations::class),
        ));
    }

    /**
     * @return list<mixed>
     */
    private function invited(): array
    {
        return $this->owner->fetchFirstColumn('SELECT address FROM iam_invitation');
    }

    /**
     * @return list<mixed>
     */
    private function organizations(): array
    {
        return $this->owner->fetchFirstColumn('SELECT name FROM organization');
    }

    private function empty(): void
    {
        $this->owner->executeStatement(
            'TRUNCATE iam_invitation, membership, organization, identity_user, event_store, audit_log CASCADE',
        );
    }
}
