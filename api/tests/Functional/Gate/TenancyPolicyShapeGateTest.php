<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Gate;

use Doctrine\DBAL\Connection;
use Erpify\Shared\Tenancy\Infrastructure\RowSecurity\TablePolicies;
use Erpify\Tests\Functional\ResolvesContainerServices;
use Erpify\Tests\Support\Database\OwnerConnection;
use Override;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The policies {@see TenancyTablePolicyGateTest} accepts are the only ones it does: each way of widening one of them,
 * made on the migrated test database and undone, leaves the table without the shape its line promises.
 *
 * @internal
 */
#[CoversNothing]
final class TenancyPolicyShapeGateTest extends KernelTestCase
{
    use ResolvesContainerServices;

    private Connection $connection;

    #[Override]
    protected function setUp(): void
    {
        self::bootKernel();
        $this->connection = $this->service(Connection::class);
    }

    /** What each way of widening the read arm does to a table whose line stays as it is. */
    #[DataProvider('provideAWiderReadArmIsNotOneCases')]
    #[Test]
    public function aWiderReadArmIsNotOne(string $statement): void
    {
        $this->andUndone(function (Connection $owner) use ($statement): void {
            $this->assertTrue($this->isHeld($owner, 'membership'));
            $owner->executeStatement('DROP POLICY membership_proven_key ON membership');
            $this->assertTrue($this->isHeld($owner, 'membership'));

            foreach (\explode(';', $statement) as $one) {
                $owner->executeStatement($one);
            }

            $this->assertFalse($this->isHeld($owner, 'membership'));
        });
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideAWiderReadArmIsNotOneCases(): iterable
    {
        $arm = 'CREATE POLICY arm ON membership FOR SELECT '
            . 'USING (NULLIF(user_id = (SELECT proven_key()), false) IS NOT NULL)';

        yield 'for every command' => [
            \str_replace(' FOR SELECT', '', $arm) . ' WITH CHECK (false)',
        ];
        yield 'for every command, with no check' => [\str_replace(' FOR SELECT', '', $arm)];
        yield 'for update' => [\str_replace('SELECT USING', 'UPDATE USING', $arm)];
        yield 'for insert' => [
            'CREATE POLICY arm ON membership FOR INSERT WITH CHECK (user_id = (SELECT proven_key()))',
        ];
        yield 'for one role' => [\str_replace(' USING', ' TO CURRENT_USER USING', $arm)];
        yield 'of another expression' => [\str_replace('USING (', 'USING (true OR ', $arm)];
        yield 'of an expression that is never null' => [\str_replace(', false) IS', ', true) IS', $arm)];
        yield 'with the key compared bare' => [\str_replace(['NULLIF(', ', false) IS NOT NULL'], '', $arm)];
        yield 'beside another' => [$arm . ';' . \str_replace('arm', 'second', $arm)];
        yield 'beside a third' => [$arm . '; CREATE POLICY third ON membership FOR DELETE USING (true)'];
        yield 'instead of the first' => [$arm . '; DROP POLICY membership_organization ON membership'];
        yield 'over a table not forced' => [$arm . '; ALTER TABLE membership NO FORCE ROW LEVEL SECURITY'];
    }

    /** A key is proven with nobody in context, whom the policy of these tables answers with an error. */
    #[Test]
    public function aTableThatRefusesNobodyHasNoReadArm(): void
    {
        $this->andUndone(function (Connection $owner): void {
            $this->assertTrue($this->isHeld($owner, 'document'));
            $owner->executeStatement(
                'CREATE POLICY arm ON document FOR SELECT '
                . 'USING (NULLIF(uploader_id = (SELECT proven_key()), false) IS NOT NULL)',
            );
            $this->assertFalse($this->isHeld($owner, 'document'));
        });
    }

    /**
     * What each way of loosening the two policies of a table with rows of nobody does to its line.
     *
     * @param 'image_organization'|'image_proven_key' $policy
     */
    #[DataProvider('provideALooserPolicyOverRowsOfNobodyIsNotOneCases')]
    #[Test]
    public function aLooserPolicyOverRowsOfNobodyIsNotOne(string $policy, string $was, string $becomes): void
    {
        $policies = [
            'image_organization' => 'USING (organization_id = (SELECT required_organization())) '
                . 'WITH CHECK (organization_id IS NOT DISTINCT FROM (SELECT current_organization()))',
            'image_proven_key' => 'FOR SELECT USING ('
                . 'NULLIF(organization_id IS NULL AND id = (SELECT proven_key()), false) IS NOT NULL)',
        ];

        $this->andUndone(function (Connection $owner) use ($policies, $policy, $was, $becomes): void {
            foreach ([$policies[$policy], \str_replace($was, $becomes, $policies[$policy])] as $turn => $body) {
                $owner->executeStatement(\sprintf('DROP POLICY %s ON image', $policy));
                $owner->executeStatement(\sprintf('CREATE POLICY %s ON image %s', $policy, $body));

                $this->assertSame(
                    0 === $turn ? 'id' : null,
                    (TablePolicies::of($owner)['image'] ?? null)?->nobodysKeyColumn(),
                    $body,
                );
            }

            $this->assertFalse($this->isHeld($owner, 'image'), 'nor is it a table with no such rows');
        });
    }

    /**
     * @return iterable<string, array{'image_organization'|'image_proven_key', string, string}>
     */
    public static function provideALooserPolicyOverRowsOfNobodyIsNotOneCases(): iterable
    {
        yield 'a write that may forget the organization' => [
            'image_organization', 'IS NOT DISTINCT FROM', 'IS NULL OR organization_id =',
        ];
        yield 'rows of nobody beside those of the organization' => [
            'image_organization', 'USING (', 'USING (organization_id IS NULL OR ',
        ];
        yield 'the row of an organization, by its key' => ['image_proven_key', 'organization_id IS NULL AND ', ''];
        yield 'every row of nobody' => ['image_proven_key', ' AND id = (SELECT proven_key())', ''];
        yield 'a write by the key' => ['image_proven_key', 'FOR SELECT ', ''];
        yield 'any row whose key is known not to be the proven one' => ['image_proven_key', ', false)', ', true)'];
    }

    #[DataProvider('provideAWiderAuditTrailIsNotOneCases')]
    #[Test]
    public function aWiderAuditTrailIsNotOne(string $condition): void
    {
        $this->andUndone(function (Connection $owner) use ($condition): void {
            $this->assertTrue($this->isALog($owner, 'audit_log'));
            $owner->executeStatement('ALTER POLICY audit_log_organization ON audit_log USING (' . $condition . ')');
            $this->assertFalse($this->isALog($owner, 'audit_log'));
        });
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideAWiderAuditTrailIsNotOneCases(): iterable
    {
        $people = 'CAST((SELECT people_being_erased()) AS uuid[])';
        $named = \sprintf('actor_id = ANY (%1$s) OR resource_id = ANY (%1$s)', $people);
        $own = 'organization_id = (SELECT current_organization()) OR ';

        yield 'everything' => ['true'];
        yield 'rows of nobody' => [$own . 'organization_id IS NULL OR NULLIF(' . $named . ', false) IS NOT NULL'];
        yield 'any row that names somebody else' => [$own . 'NULLIF(' . $named . ', true) IS NOT NULL'];
        yield 'any row while somebody is being erased' => [$own . '(' . $named . ') IS NOT NULL'];
        yield 'the people compared bare' => [$own . $named];
    }

    /** What each way of widening the policies of the event log does to a table whose line stays as it is. */
    #[DataProvider('provideAWiderEventLogIsNotOneCases')]
    #[Test]
    public function aWiderEventLogIsNotOne(string $statement): void
    {
        $this->andUndone(function (Connection $owner) use ($statement): void {
            $this->assertTrue($this->isALog($owner, 'event_store'));
            $owner->executeStatement($statement);
            $this->assertFalse($this->isALog($owner, 'event_store'));
        });
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideAWiderEventLogIsNotOneCases(): iterable
    {
        yield 'a fourth policy' => ['CREATE POLICY more ON event_store FOR DELETE USING (true)'];
        yield 'a second one for reading' => ['CREATE POLICY more ON event_store FOR SELECT USING (true)'];
        yield 'one for every command' => ['CREATE POLICY more ON event_store USING (true)'];
        yield 'a read of nobody' => ['ALTER POLICY event_store_read ON event_store USING (tenant_id IS NULL)'];
        yield 'an append for anybody' => ['ALTER POLICY event_store_append ON event_store WITH CHECK (true)'];
        yield 'a rewrite for anybody' => ['ALTER POLICY event_store_erasure ON event_store USING (true)'];
        yield 'a rewrite that writes anything' => [
            'ALTER POLICY event_store_erasure ON event_store WITH CHECK (true)',
        ];
        yield 'one role alone' => ['ALTER POLICY event_store_read ON event_store TO CURRENT_USER'];
        yield 'one that is gone' => ['DROP POLICY event_store_erasure ON event_store'];
        yield 'not forced' => ['ALTER TABLE event_store NO FORCE ROW LEVEL SECURITY'];
    }

    private function isALog(Connection $connection, string $table): bool
    {
        return (TablePolicies::of($connection)[$table] ?? null)?->holdRowsOfALog() ?? false;
    }

    private function isHeld(Connection $connection, string $table): bool
    {
        return (TablePolicies::of($connection)[$table] ?? null)?->holdRowsToOrganization() ?? false;
    }

    /**
     * Runs work on the schema as its owner, and takes back whatever it did.
     *
     * @param callable(Connection): void $work
     */
    private function andUndone(callable $work): void
    {
        $owner = OwnerConnection::openBeside($this->connection);
        $owner->beginTransaction();

        try {
            $work($owner);
        } finally {
            $owner->rollBack();
            $owner->close();
        }
    }
}
