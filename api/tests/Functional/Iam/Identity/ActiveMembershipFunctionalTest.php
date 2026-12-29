<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Iam\Identity;

use Closure;
use Doctrine\DBAL\Connection;
use Erpify\Iam\Identity\Infrastructure\Security\ActiveMembershipListener;
use Erpify\Organization\Membership\Application\FindMembershipStanding;
use Erpify\Organization\Membership\Domain\MembershipStanding;
use Erpify\Tests\Functional\AuthenticatesFunctionalRequests;
use Erpify\Tests\Support\Database\OwnerConnection;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;

/**
 * What a request may do is what the membership says when it arrives: the session was opened before each change here,
 * and nothing retires it.
 *
 * @internal
 */
#[CoversClass(ActiveMembershipListener::class)]
final class ActiveMembershipFunctionalTest extends WebTestCase
{
    use AuthenticatesFunctionalRequests;

    private const string OF_ADMINISTRATORS = '/api/v1/backoffice/users';

    private const string OF_ANYBODY = '/api/v1/me';

    private KernelBrowser $client;

    #[Override]
    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
        $this->authenticateAdminClient($this->client);
        $this->assertSame(200, $this->get(self::OF_ADMINISTRATORS));
    }

    protected function tearDown(): void
    {
        // Seats the membership again whatever the case did to it: the row is shared with every other class.
        $this->authenticateAdminClient($this->client);
        parent::tearDown();
    }

    #[Test]
    public function aRoleTakenAwayIsGoneOnTheNextRequest(): void
    {
        $this->changeTheMembership('UPDATE membership SET roles = \'["VIEWER"]\'');

        $this->assertSame(403, $this->get(self::OF_ADMINISTRATORS));
        $this->assertSame(200, $this->get(self::OF_ANYBODY));
        $this->assertSame('ACTIVE', $this->statusOfTheSeatedSession());
    }

    #[Test]
    public function aSuspendedMemberIsRefusedOnTheNextRequestAndHasToSignInAgain(): void
    {
        $this->changeTheMembership("UPDATE membership SET status = 'SUSPENDED'");

        $this->assertSame(401, $this->get(self::OF_ANYBODY));
        $this->assertStringContainsString('"session-expired"', (string) $this->client->getResponse()->getContent());

        $this->changeTheMembership("UPDATE membership SET status = 'ACTIVE'");
        $this->assertSame(401, $this->get(self::OF_ANYBODY));
    }

    #[Test]
    public function somebodyWhoIsNoLongerAMemberIsRefusedOnTheNextRequest(): void
    {
        $this->changeTheMembership('DELETE FROM membership');

        $this->assertSame(401, $this->get(self::OF_ANYBODY));
    }

    /** Not knowing what somebody may do is not the same as knowing that they may do nothing. */
    #[Test]
    public function aMembershipThatCannotBeReadRefusesTheRequestAsUnavailable(): void
    {
        $status = $this->withTheMembershipsUnreadable(fn (): int => $this->get(self::OF_ANYBODY));

        $this->assertSame(503, $status);
        $this->assertSame(200, $this->get(self::OF_ANYBODY));
    }

    /** The server's own count of the scans of the table: every authenticated request pays for this one. */
    #[Test]
    public function theMembershipIsReadInOneScan(): void
    {
        $connection = $this->functionalConnection();
        $memberships = self::getContainer()->get(FindMembershipStanding::class);
        $this->assertInstanceOf(FindMembershipStanding::class, $memberships);
        $userId = $connection->fetchOne(
            'SELECT id FROM identity_user WHERE email = ?',
            [self::FUNCTIONAL_ADMIN_EMAIL],
        );
        $this->assertIsString($userId);
        $connection->beginTransaction();

        try {
            $before = $this->scansOfMembership($connection);
            $standing = $memberships->in(self::FUNCTIONAL_ORGANIZATION_ID, $userId);
            $read = $this->scansOfMembership($connection) - $before;
        } finally {
            $connection->rollBack();
        }

        $this->assertInstanceOf(MembershipStanding::class, $standing);
        $this->assertSame(1, $read);
    }

    private function scansOfMembership(Connection $connection): int
    {
        $scans = $connection->fetchOne(
            "SELECT seq_scan + idx_scan FROM pg_stat_xact_user_tables WHERE relname = 'membership'",
        );
        $this->assertIsInt($scans);

        return $scans;
    }

    private function changeTheMembership(string $statement): void
    {
        $changed = OwnerConnection::beside($this->functionalConnection())->executeStatement(
            $statement . ' WHERE user_id = (SELECT id FROM identity_user WHERE email = ?)',
            [self::FUNCTIONAL_ADMIN_EMAIL],
        );

        $this->assertSame(1, $changed);
    }

    /** @param Closure(): int $request */
    private function withTheMembershipsUnreadable(Closure $request): int
    {
        $owner = OwnerConnection::beside($this->functionalConnection());
        $owner->executeStatement('REVOKE SELECT ON membership FROM erpify_app');

        try {
            return $request();
        } finally {
            $owner->executeStatement('GRANT SELECT ON membership TO erpify_app');
        }
    }

    private function get(string $path): int
    {
        $this->client->request(Request::METHOD_GET, $path);

        return $this->client->getResponse()->getStatusCode();
    }
}
