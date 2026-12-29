<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Backoffice\Audit\Infrastructure\Persistence\Dbal;

use Doctrine\DBAL\Connection;
use Erpify\Backoffice\Audit\Infrastructure\Persistence\Dbal\OrganizationActions;
use Erpify\Shared\Uuid\Domain\Uuid;
use Erpify\Tests\Functional\ResolvesContainerServices;
use Erpify\Tests\Functional\SeatsAnOrganization;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * @internal
 */
#[CoversClass(OrganizationActions::class)]
final class OrganizationActionsTest extends KernelTestCase
{
    use RecordsActionsOfAnOrganization;
    use ResolvesContainerServices;
    use SeatsAnOrganization;

    private Connection $connection;

    #[Override]
    protected function setUp(): void
    {
        self::bootKernel();
        $this->connection = $this->service(Connection::class);
        $this->connection->beginTransaction();
    }

    protected function tearDown(): void
    {
        $this->connection->rollBack();
        parent::tearDown();
    }

    #[Test]
    public function eachActionIsFoundOnceWhateverItsCase(): void
    {
        $organizationId = $this->recorded('ROUTE_TWO', 'ROUTE_ONE', 'ROUTE_ONE', 'LOGIN');

        $this->assertSame(['ROUTE_ONE', 'ROUTE_TWO'], $this->actionsOf($organizationId, 'route'));
        $this->assertSame([], $this->actionsOf($organizationId, 'nothing'));
    }

    #[Test]
    public function aWildcardIsTakenLiterally(): void
    {
        $organizationId = $this->recorded('100%_a\b', '100XYa\b', '100%_acb');

        $this->assertSame(['100%_a\b'], $this->actionsOf($organizationId, '100%_a\b'));
    }

    /** Another organization's vocabulary is not told either: a fragment that only it recorded finds nothing. */
    #[Test]
    public function onlyTheActionsOfTheOrganizationAreLookedAt(): void
    {
        $this->recorded('THEIRS_ONLY');
        $mine = $this->recorded('MINE_ONLY');

        $this->assertSame(['MINE_ONLY'], $this->actionsOf($mine, '_only'));
    }

    #[Test]
    public function anEmptyTrailHasNone(): void
    {
        $this->assertSame([], $this->actionsOf($this->recorded(), 'route'));
    }

    /** The organization whose trail holds these actions, and which is left in context. */
    private function recorded(string ...$actions): string
    {
        $organizationId = $this->enterOrganization(Uuid::generate());

        foreach ($actions as $action) {
            $this->record($this->connection, $action, $organizationId);
        }

        return $organizationId;
    }

    /**
     * @return list<string>
     */
    private function actionsOf(string $organizationId, string $text): array
    {
        return (new OrganizationActions($this->connection))->containing($organizationId, $text);
    }
}
