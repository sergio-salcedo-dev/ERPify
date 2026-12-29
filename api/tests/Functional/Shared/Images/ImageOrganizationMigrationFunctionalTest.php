<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Shared\Images;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\Exception\AbortMigration;
use Doctrine\ORM\EntityManagerInterface;
use DoctrineMigrations\Version20261229053000;
use Erpify\Shared\Uuid\Domain\Uuid;
use Erpify\Tests\Functional\ResolvesContainerServices;
use Erpify\Tests\Support\Database\OwnerConnection;
use Erpify\Tests\Support\RepositoryRoot;
use Override;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Whose each kind of image becomes when the migration runs over rows that name nobody, and what either direction
 * refuses. The statements run for real, in a transaction that is rolled back.
 *
 * @internal
 */
#[CoversNothing]
final class ImageOrganizationMigrationFunctionalTest extends KernelTestCase
{
    use ResolvesContainerServices;

    private Connection $owner;

    #[Override]
    protected function setUp(): void
    {
        self::bootKernel();
        require_once \dirname(__DIR__, 4) . '/migrations/2026/Version20261229053000.php';
        $this->owner = OwnerConnection::openBeside($this->service(EntityManagerInterface::class)->getConnection());
        $this->owner->beginTransaction();
        $this->owner->executeStatement('TRUNCATE organization, image CASCADE');
    }

    protected function tearDown(): void
    {
        $this->owner->rollBack();
        $this->owner->close();
        parent::tearDown();
    }

    #[Test]
    public function eachImageBecomesItsHoldersAndTheRestNobodys(): void
    {
        $this->organization();
        $this->migrate('down');
        [$first, $second] = [$this->owner->fetchOne('SELECT id FROM organization'), $this->organization()];
        $this->assertIsString($first);
        $expected = [];

        foreach ([$first, $second] as $organizationId) {
            $document = $this->document($organizationId);
            $expected[$this->logoOf($organizationId)] = $organizationId;
            $expected[$this->image($document)] = $organizationId;
        }

        $expected[$this->image()] = null;
        $expected[$this->avatar()] = null;
        \ksort($expected);

        $this->migrate('up');

        $this->assertSame(
            $expected,
            $this->owner->fetchAllKeyValue('SELECT id, organization_id FROM image ORDER BY id'),
        );
        $this->assertTrue($this->refuses('down'), 'the version before shows an image to whoever has its id');
    }

    #[Test]
    public function aPreviewWhoseDocumentIsGoneIsTheOnlyOrganizationsOrStopsTheMigration(): void
    {
        $organizationId = $this->organization();
        $this->migrate('down');
        $orphan = $this->image(Uuid::generate());
        $other = $this->organization();

        $this->assertTrue($this->refuses('up'), 'nothing says which of the two it is of');

        $this->owner->executeStatement('DELETE FROM organization WHERE id = ?', [$other]);
        $this->migrate('up');

        $this->assertSame(
            [$orphan => $organizationId],
            $this->owner->fetchAllKeyValue('SELECT id, organization_id FROM image'),
        );
        $this->assertFalse($this->refuses('down'));
    }

    /**
     * A logo stored before the migration and attached to its bank after it is of nobody, and no request shows it. The
     * statements of the deployment guide are run as they are written there.
     */
    #[Test]
    public function theGuideFindsAndRepairsALogoAttachedWhileItMigrated(): void
    {
        [$unattached, $repair, $unheld] = $this->statementsOfTheGuide();
        $organizationId = $this->organization();
        $this->logoOf($organizationId);
        $this->owner->executeStatement('UPDATE image SET organization_id = ?', [$organizationId]);
        $this->assertSame([], $this->owner->fetchAllAssociative($unattached));

        $other = $this->organization();
        $late = $this->logoOf($other);
        $this->avatar();
        $abandoned = $this->image();

        $this->assertSame([$other => $late], $this->owner->fetchAllKeyValue($unattached));
        $this->assertSame(
            [$abandoned],
            $this->owner->fetchFirstColumn($unheld),
            'one a bank or a user holds is not left over',
        );

        $this->assertSame(1, $this->owner->executeStatement($repair));
        $this->assertSame([], $this->owner->fetchAllAssociative($unattached));
        $this->assertSame($other, $this->owner->fetchOne('SELECT organization_id FROM image WHERE id = ?', [$late]));
    }

    /**
     * @return array{string, string, string}
     */
    private function statementsOfTheGuide(): array
    {
        $guide = \file_get_contents(RepositoryRoot::path() . '/docs/deployment-guide.md');
        $this->assertIsString($guide);
        $this->assertSame(
            1,
            \preg_match('/^### The release that gives images an organization$(.+?)^### /ms', $guide, $section),
        );
        \preg_match_all('/^```sql\n(.+?)^```$/ms', $section[1], $statements);
        $this->assertCount(3, $statements[1]);

        return [$statements[1][0], $statements[1][1], $statements[1][2]];
    }

    private function migrate(string $direction): void
    {
        foreach ($this->statementsOf($direction) as $statement) {
            $this->owner->executeStatement($statement);
        }
    }

    private function refuses(string $direction): bool
    {
        try {
            $this->statementsOf($direction);
        } catch (AbortMigration) {
            return true;
        }

        return false;
    }

    /**
     * @return list<string>
     */
    private function statementsOf(string $direction): array
    {
        $migration = new Version20261229053000($this->owner, new NullLogger());
        'up' === $direction ? $migration->up(new Schema()) : $migration->down(new Schema());
        $statements = [];

        foreach ($migration->getSql() as $query) {
            $statements[] = $query->getStatement();
        }

        $this->assertNotSame([], $statements);

        return $statements;
    }

    private function organization(): string
    {
        $id = Uuid::generate();
        $this->owner->executeStatement(
            "INSERT INTO organization (id, name, created_at, updated_at) VALUES (?, 'Planted', now(), now())",
            [$id],
        );

        return $id;
    }

    private function document(string $organizationId): string
    {
        $id = Uuid::generate();
        $this->owner->executeStatement(
            'INSERT INTO document_series (id, organization_id, created_at) VALUES (?, ?, now())',
            [$id, $organizationId],
        );
        $this->owner->executeStatement(
            'INSERT INTO document (id, organization_id, scope_id, series_id, uploader_id, state, digest, size_bytes, '
            . 'idempotency_key_hash, created_at, updated_at) '
            . "VALUES (:id, :organization, gen_random_uuid(), :id, gen_random_uuid(), 'ready', :digest, 1, :digest, "
            . 'now(), now())',
            ['id' => $id, 'organization' => $organizationId, 'digest' => \hash('sha256', $id)],
        );

        return $id;
    }

    private function logoOf(string $organizationId): string
    {
        $image = $this->image();
        $this->owner->executeStatement(
            'INSERT INTO bank (id, organization_id, name, name_normalized, short_name, logo_image_id, created_at, '
            . "updated_at) VALUES (:id, :id, 'Bank', 'bank', 'BANK', :image, now(), now())",
            ['id' => $organizationId, 'image' => $image],
        );

        return $image;
    }

    private function avatar(): string
    {
        $image = $this->image();
        $id = Uuid::generate();
        $this->owner->executeStatement(
            'INSERT INTO identity_user (id, email, roles, status, failed_attempts, privileged_lockout_seq, '
            . 'privileged_lockout_reported_seq, avatar_image_id, created_at, updated_at) '
            . "VALUES (:id, :email, '[]', 'ACTIVE', 0, 0, 0, :image, now(), now())",
            ['id' => $id, 'email' => $id . '@erpify.test', 'image' => $image],
        );

        return $image;
    }

    private function image(?string $originId = null): string
    {
        $id = Uuid::generate();
        $this->owner->executeStatement(
            'INSERT INTO image (id, digest, media_type, width, height, byte_size, origin_type, origin_id, '
            . "origin_part, created_at) VALUES (?, ?, 'image/png', 1, 1, 1, ?, ?, ?, now())",
            [
                $id,
                \hash('sha256', $id),
                null === $originId ? null : 'Documents.Document',
                $originId,
                null === $originId ? null : 1,
            ],
        );

        return $id;
    }
}
