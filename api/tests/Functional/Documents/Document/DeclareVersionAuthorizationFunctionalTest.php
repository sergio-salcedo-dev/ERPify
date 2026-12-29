<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Documents\Document;

use Erpify\Documents\Document\Domain\DocumentState;
use Erpify\Documents\Document\Infrastructure\Controller\DeclareVersionController;
use Erpify\Documents\Document\Infrastructure\Security\DocumentPermission;
use Erpify\Shared\Access\Domain\Role;
use Erpify\Shared\Uuid\Domain\Uuid;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use ReflectionAttribute;
use ReflectionClass;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Who may file a new version of a document, role by role through the kernel and against real Postgres: a manager, of
 * a document it uploaded, and an administrator, of any; never an editor, a viewer, an audit reader or a caller with no
 * session — and being admitted opens none of the document's reads, its re-scan or its erasure to a manager.
 *
 * @internal
 */
#[CoversClass(DeclareVersionController::class)]
final class DeclareVersionAuthorizationFunctionalTest extends WebTestCase
{
    use DrivesVersionDeclares;

    #[Override]
    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
        $this->enterOrganization();
        $this->emptyDocumentTables();
    }

    protected function tearDown(): void
    {
        $this->emptyDocumentTables();
        parent::tearDown();
    }

    #[Test]
    public function aManagerFilesAVersionOfADocumentItUploaded(): void
    {
        $manager = $this->seat([Role::MANAGER->value]);
        $own = $this->plantReadyUploadOf($manager);

        $this->declareVersionOf($own);

        $this->assertStatus(Response::HTTP_CREATED);
        $this->assertSame($own, $this->connection()->fetchOne(
            'SELECT predecessor_id FROM upload_intent WHERE id = CAST(:id AS UUID)',
            ['id' => $this->declaredIntent()],
        ));
    }

    #[Test]
    public function anAdministratorFilesAVersionOfADocumentSomebodyElseUploaded(): void
    {
        $this->seat([Role::ADMIN->value]);
        $foreign = $this->plantReadyUploadOf(Uuid::generate());

        $this->declareVersionOf($foreign);

        $this->assertStatus(Response::HTTP_CREATED);
        $this->declaredIntent();
        $this->assertSame(1, $this->intentsNaming($foreign));
    }

    /**
     * @param list<string> $roles
     */
    #[Test]
    #[DataProvider('provideARoleSetWithoutTheVersionPermissionMayNotDeclareAVersionCases')]
    public function aRoleSetWithoutTheVersionPermissionMayNotDeclareAVersion(array $roles): void
    {
        $own = $this->plantReadyUploadOf($this->seat($roles));

        $this->declareVersionOf($own);

        $this->assertStatus(Response::HTTP_FORBIDDEN);
        $this->assertSame(0, $this->intentsNaming($own));
    }

    /**
     * An editor may file evidence (`document.write`) and still files no version, not even of its own upload; a viewer
     * and an audit reader hold neither permission, and reading the audit trail adds nothing to an editor.
     *
     * @return iterable<string, array{list<string>}>
     */
    public static function provideARoleSetWithoutTheVersionPermissionMayNotDeclareAVersionCases(): iterable
    {
        yield 'editor' => [[Role::EDITOR->value]];

        yield 'viewer' => [[Role::VIEWER->value]];

        yield 'audit reader' => [[Role::AUDIT_READER->value]];

        yield 'editor and audit reader' => [[Role::EDITOR->value, Role::AUDIT_READER->value]];
    }

    #[Test]
    public function aCallerWithNoSessionIsUnauthenticatedAndDeclaresNothing(): void
    {
        $first = $this->plantVersion(DocumentState::Ready);

        $this->declareVersionOf($first);

        $this->assertStatus(Response::HTTP_UNAUTHORIZED);
        $this->assertSame(0, $this->intentsNaming($first));
    }

    #[Test]
    public function aManagerReadsNothingOfADocumentItMayFileAVersionOf(): void
    {
        $own = $this->plantReadyUploadOf($this->seat([Role::MANAGER->value]));

        $reads = ['/' . $own . '/content', '/' . $own . '/preview/1', '/' . $own . '/custody', '/series/' . $own, ''];

        foreach ($reads as $read) {
            $this->get('/api/v1/documents' . $read);
            $this->assertStatus(Response::HTTP_FORBIDDEN);
        }
    }

    #[Test]
    public function aManagerMayNeitherRescanNorEraseAVersionItOwns(): void
    {
        $manager = $this->seat([Role::MANAGER->value]);
        $own = $this->plantReadyUploadOf($manager);
        $failed = $this->plantVersion(DocumentState::ScanFailed, $own, $manager);

        $this->post('/api/v1/documents/' . $failed . '/rescan', ['reason' => 'failure_investigated']);
        $this->assertStatus(Response::HTTP_FORBIDDEN);

        $erasure = ['reason' => 'uploaded_in_error', 'currentPassword' => 'functional-password'];
        $this->post('/api/v1/documents/' . $failed . '/erase', $erasure);
        $this->assertStatus(Response::HTTP_FORBIDDEN);
        $this->post('/api/v1/documents/series/' . $own . '/erase', $erasure);
        $this->assertStatus(Response::HTTP_FORBIDDEN);

        $this->assertSame(DocumentState::ScanFailed->value, $this->stateOfDocument($failed));
        $this->assertSame(DocumentState::Ready->value, $this->stateOfDocument($own));
    }

    #[Test]
    public function theDeclareAsksToWriteAndToFileVersionsAndNeverToDownload(): void
    {
        $grants = \array_map(
            static fn (ReflectionAttribute $grant): mixed => $grant->newInstance()->attribute,
            (new ReflectionClass(DeclareVersionController::class))->getAttributes(IsGranted::class),
        );

        $this->assertSame([DocumentPermission::WRITE, DocumentPermission::VERSION], $grants);
    }
}
