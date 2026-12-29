<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Iam\Session;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Erpify\Iam\Session\Application\OrganizationsLastOpened;
use Erpify\Iam\Session\Infrastructure\Persistence\Doctrine\DbalOrganizationSessions;
use Erpify\Shared\Uuid\Domain\Uuid;
use Erpify\Tests\Double\Tenancy\FixedTenantContext;
use Erpify\Tests\Functional\ResolvesContainerServices;
use Erpify\Tests\Functional\SeatsAnOrganization;
use Erpify\Tests\Support\Database\OwnerConnection;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The statement itself, over sessions of two instants whose ids sort the other way round.
 *
 * @internal
 */
#[CoversClass(DbalOrganizationSessions::class)]
#[CoversClass(OrganizationsLastOpened::class)]
final class OrganizationsLastOpenedFunctionalTest extends KernelTestCase
{
    use ResolvesContainerServices;
    use SeatsAnOrganization;

    private const string FIRST = FixedTenantContext::ORGANIZATION_ID;

    private const string SECOND = FixedTenantContext::OTHER_ORGANIZATION_ID;

    private const string LOWER = '0190a1b2-0000-7e5f-8a9b-0c1d2e3f4a01';

    private const string HIGHER = '0190a1b2-ffff-7e5f-8a9b-0c1d2e3f4a02';

    private Connection $owner;

    private string $userId;

    #[Override]
    protected function setUp(): void
    {
        self::bootKernel();
        $this->owner = OwnerConnection::beside($this->service(EntityManagerInterface::class)->getConnection());
        $this->userId = Uuid::generate();
        $this->seatOrganization(self::FIRST);
        $this->seatOrganization(self::SECOND);
    }

    protected function tearDown(): void
    {
        $this->owner->executeStatement('DELETE FROM iam_session WHERE user_id = CAST(? AS uuid)', [$this->userId]);
        parent::tearDown();
    }

    #[Test]
    public function theInstantDecidesAndNotTheId(): void
    {
        $this->opened(self::HIGHER, self::FIRST, '2026-07-01 10:00:00');
        $this->opened(self::LOWER, self::SECOND, '2026-07-02 10:00:00');

        $this->assertSame([self::SECOND, self::FIRST], $this->lastOpened());
    }

    #[Test]
    public function oneWhoseOrganizationTheyNeverConfirmedSaysNothing(): void
    {
        $this->opened(self::LOWER, self::SECOND, '2026-07-01 10:00:00');
        $this->opened(self::HIGHER, self::FIRST, '2026-07-02 10:00:00', 'true');

        $this->assertSame([self::SECOND], $this->lastOpened());
    }

    /** @return list<string> */
    private function lastOpened(): array
    {
        return $this->service(OrganizationsLastOpened::class)->by($this->userId);
    }

    private function opened(string $id, string $organizationId, string $at, string $choiceOwed = 'false'): void
    {
        $this->owner->executeStatement(
            'INSERT INTO iam_session (id, user_id, organization_id, device, status, expires_at, revoked_at, '
            . 'created_at, updated_at, choice_owed) VALUES (CAST(:id AS uuid), CAST(:userId AS uuid), '
            . "CAST(:organizationId AS uuid), 'a device', 'REVOKED', :at, :at, :at, :at, CAST(:owed AS boolean))",
            [
                'id' => $id,
                'userId' => $this->userId,
                'organizationId' => $organizationId,
                'at' => $at,
                'owed' => $choiceOwed,
            ],
        );
    }
}
