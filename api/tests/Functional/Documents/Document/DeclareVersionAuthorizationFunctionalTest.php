<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Documents\Document;

use Erpify\Documents\Document\Domain\DocumentState;
use Erpify\Documents\Document\Infrastructure\Controller\DeclareVersionController;
use Erpify\Documents\Document\Infrastructure\Security\DocumentPermission;
use Erpify\Shared\Access\Domain\Role;
use Erpify\Tests\Functional\AuthenticatesFunctionalRequests;
use Erpify\Tests\Support\Dig;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use ReflectionAttribute;
use ReflectionClass;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Who may file a new version of a document, role by role through the kernel and against real Postgres: a manager and
 * an administrator, never an editor, a viewer, an audit reader or a caller with no session — and that being admitted
 * opens none of the document's reads to a manager.
 *
 * @internal
 */
#[CoversClass(DeclareVersionController::class)]
final class DeclareVersionAuthorizationFunctionalTest extends WebTestCase
{
    use AuthenticatesFunctionalRequests;
    use PlantsVersionSeries;

    private KernelBrowser $client;

    #[Override]
    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
        $this->emptyDocumentTables();
    }

    protected function tearDown(): void
    {
        $this->emptyDocumentTables();
        parent::tearDown();
    }

    /**
     * @param list<string> $roles
     */
    #[Test]
    #[DataProvider('provideAVersionOfAReadyDocumentIsDeclaredByARoleThatMayFileVersionsCases')]
    public function aVersionOfAReadyDocumentIsDeclaredByARoleThatMayFileVersions(array $roles): void
    {
        $this->authenticateAs($this->client, self::roleEmail($roles), $roles);
        $first = $this->plantVersion(DocumentState::Ready);

        $this->send(Request::METHOD_POST, '/api/v1/documents/' . $first . '/versions', $this->declaration());

        $this->assertStatus(Response::HTTP_CREATED);
        $data = Dig::value(\json_decode((string) $this->client->getResponse()->getContent(), true), 'data');
        $this->assertSame('declared', Dig::value($data, 'state'));
        $intentId = Dig::string($data, 'id');
        $this->forgetAfterTest($intentId);
        $this->assertSame($first, $this->connection()->fetchOne(
            'SELECT predecessor_id FROM upload_intent WHERE id = CAST(:id AS UUID)',
            ['id' => $intentId],
        ));
    }

    /**
     * @return iterable<string, array{list<string>}>
     */
    public static function provideAVersionOfAReadyDocumentIsDeclaredByARoleThatMayFileVersionsCases(): iterable
    {
        yield 'manager' => [[Role::MANAGER->value]];

        yield 'administrator' => [[Role::ADMIN->value]];
    }

    /**
     * @param list<string> $roles
     */
    #[Test]
    #[DataProvider('provideARoleWithoutTheVersionPermissionMayNotDeclareAVersionCases')]
    public function aRoleWithoutTheVersionPermissionMayNotDeclareAVersion(array $roles): void
    {
        $this->authenticateAs($this->client, self::roleEmail($roles), $roles);
        $first = $this->plantVersion(DocumentState::Ready);

        $this->send(Request::METHOD_POST, '/api/v1/documents/' . $first . '/versions', $this->declaration());

        $this->assertStatus(Response::HTTP_FORBIDDEN);
        $this->assertSame(0, $this->intentsNaming($first));
    }

    /**
     * An editor may file evidence (`document.write`) and still files no version; a viewer and an audit reader hold
     * neither permission.
     *
     * @return iterable<string, array{list<string>}>
     */
    public static function provideARoleWithoutTheVersionPermissionMayNotDeclareAVersionCases(): iterable
    {
        yield 'editor' => [[Role::EDITOR->value]];

        yield 'viewer' => [[Role::VIEWER->value]];

        yield 'audit reader' => [[Role::AUDIT_READER->value]];
    }

    #[Test]
    public function anAnonymousCallerIsUnauthenticatedAndDeclaresNothing(): void
    {
        $first = $this->plantVersion(DocumentState::Ready);

        $this->send(Request::METHOD_POST, '/api/v1/documents/' . $first . '/versions', $this->declaration());

        $this->assertStatus(Response::HTTP_UNAUTHORIZED);
        $this->assertSame(0, $this->intentsNaming($first));
    }

    #[Test]
    public function aManagerWhoMayFileAVersionReadsNeitherTheOriginalNorItsPreviewNorItsSeries(): void
    {
        $this->authenticateAs($this->client, self::roleEmail([Role::MANAGER->value]), [Role::MANAGER->value]);
        $first = $this->plantVersion(DocumentState::Ready);

        foreach (['/content', '/preview/1', '/custody'] as $read) {
            $this->send(Request::METHOD_GET, '/api/v1/documents/' . $first . $read);
            $this->assertStatus(Response::HTTP_FORBIDDEN);
        }

        $this->send(Request::METHOD_GET, '/api/v1/documents/series/' . $first);
        $this->assertStatus(Response::HTTP_FORBIDDEN);
        $this->send(Request::METHOD_GET, '/api/v1/documents');
        $this->assertStatus(Response::HTTP_FORBIDDEN);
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

    /**
     * One seated user per role set, so a row left by one case never lends its roles to the next.
     *
     * @param list<string> $roles
     */
    private static function roleEmail(array $roles): string
    {
        return 'version-routes-' . \strtolower(\implode('-', $roles)) . '@erpify.test';
    }

    private function intentsNaming(string $predecessorId): int
    {
        return $this->intOf($this->connection()->fetchOne(
            'SELECT COUNT(*) FROM upload_intent WHERE predecessor_id = CAST(:id AS UUID)',
            ['id' => $predecessorId],
        ));
    }

    /**
     * @return array<string, mixed>
     */
    private function declaration(): array
    {
        return ['size' => 10, 'retentionReason' => 'technical-file', 'legalBasis' => 'contract'];
    }

    /**
     * @param array<string, mixed>|null $payload
     */
    private function send(string $method, string $uri, ?array $payload = null): void
    {
        $this->client->request(
            $method,
            $uri,
            server: ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'],
            content: null === $payload ? null : (string) \json_encode($payload),
        );
    }

    private function assertStatus(int $expected): void
    {
        $this->assertSame(
            $expected,
            $this->client->getResponse()->getStatusCode(),
            (string) $this->client->getResponse()->getContent(),
        );
    }
}
