<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Documents\Document;

use Erpify\Documents\Document\Application\Upload\DeclareUpload;
use Erpify\Documents\Document\Domain\DocumentState;
use Erpify\Documents\Document\Domain\Storage\DocumentStorage;
use Erpify\Documents\Document\Domain\Storage\StorageArea;
use Erpify\Documents\Document\Domain\Upload\UploadIntentState;
use Erpify\Documents\Document\Domain\UploadLimits;
use Erpify\Documents\Document\Infrastructure\Controller\DeclareVersionController;
use Erpify\Shared\Access\Domain\Role;
use Erpify\Shared\Uuid\Domain\Uuid;
use Erpify\Tests\Support\Database\OwnerConnection;
use Erpify\Tests\Support\Dig;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Which documents a caller admitted to the new-version declare reaches, through the kernel and against real Postgres.
 * A caller who may not read documents reaches only the ones it uploaded: somebody else's answers exactly as an id
 * naming nothing does, whatever state that document and its series are in, while its own answers what is true.
 *
 * @internal
 */
#[CoversClass(DeclareVersionController::class)]
#[CoversClass(DeclareUpload::class)]
final class DeclareVersionReachFunctionalTest extends WebTestCase
{
    use DrivesVersionDeclares;

    private const string NOT_READY = 'document-predecessor-not-ready';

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
        $storage = self::getContainer()->get(DocumentStorage::class);
        $this->assertInstanceOf(DocumentStorage::class, $storage);

        foreach ($this->connection()->fetchFirstColumn('SELECT scope_id FROM upload_intent') as $scope) {
            $storage->delete(StorageArea::Staging, $this->stringOf($scope));
            $storage->delete(StorageArea::Final, $this->stringOf($scope));
        }

        $this->emptyDocumentTables();
        parent::tearDown();
    }

    /**
     * @param list<string> $roles
     */
    #[Test]
    #[DataProvider('provideADocumentSomebodyElseUploadedAnswersAsAnAbsentOneCases')]
    public function aDocumentSomebodyElseUploadedAnswersAsAnAbsentOne(array $roles, string $standing): void
    {
        $this->seat($roles);
        $foreign = $this->plantForeign($standing);

        $this->declareVersionOf(Uuid::generate());
        $this->assertProblem(Response::HTTP_CONFLICT, self::NOT_READY);
        $absent = $this->answerWithoutItsRequestId();

        $this->declareVersionOf($foreign);

        $this->assertProblem(Response::HTTP_CONFLICT, self::NOT_READY);
        $this->assertSame($absent, $this->answerWithoutItsRequestId());
        $this->assertSame(0, $this->intentsNaming($foreign));
    }

    /**
     * Reading the audit trail hands a manager the ids of the documents an administrator opened; it must hand it
     * nothing about them.
     *
     * @return iterable<string, array{list<string>, string}>
     */
    public static function provideADocumentSomebodyElseUploadedAnswersAsAnAbsentOneCases(): iterable
    {
        $auditReadingManager = [Role::MANAGER->value, Role::AUDIT_READER->value];

        $standings = ['ready with a free slot', 'ready with its slot taken', 'in a closed series', 'received'];

        foreach ($standings as $standing) {
            yield 'manager, ' . $standing => [[Role::MANAGER->value], $standing];

            yield 'manager reading the audit trail, ' . $standing => [$auditReadingManager, $standing];
        }
    }

    #[Test]
    public function aManagerIsToldTheTruthAboutADocumentItUploaded(): void
    {
        $manager = $this->seat([Role::MANAGER->value]);

        $received = $this->plantVersion(DocumentState::Received, uploaderId: $manager);
        $this->declareVersionOf($received);
        $this->assertProblem(Response::HTTP_CONFLICT, self::NOT_READY);

        $taken = $this->plantReadyUploadOf($manager);
        $this->plantVersion(DocumentState::Ready, $taken);
        $this->declareVersionOf($taken);
        $this->assertProblem(Response::HTTP_CONFLICT, 'document-version-slot-taken');

        $closed = $this->plantReadyUploadOf($manager);
        $this->closeSeries($closed);
        $this->declareVersionOf($closed);
        $this->assertProblem(Response::HTTP_CONFLICT, 'document-series-closed');

        $free = $this->plantReadyUploadOf($manager);
        $this->declareVersionOf('not-a-uuid');
        $this->assertProblem(Response::HTTP_BAD_REQUEST, 'invalid-uuid');
        $this->declareVersionOf($free, ['size' => 0]);
        $this->assertProblem(Response::HTTP_UNPROCESSABLE_ENTITY, 'validation-failed');

        $keyed = ['idempotencyKey' => 'own-version', 'sha256' => \hash('sha256', 'v')];
        $this->declareVersionOf($free, $keyed);
        $this->assertStatus(Response::HTTP_CREATED);
        $intent = $this->declaredIntent();
        $this->declareVersionOf($free, $keyed);
        $this->assertStatus(Response::HTTP_OK);
        $this->assertSame($intent, Dig::value($this->answer(), 'data', 'id'));
    }

    #[Test]
    public function aCallerAtItsCapOfLiveIntentsIsRateLimitedBeforeThePredecessorIsRead(): void
    {
        $manager = $this->seat([Role::MANAGER->value]);

        for ($held = 0; $held < UploadLimits::MAX_LIVE_DECLARED_PER_ACTOR; ++$held) {
            $this->plantIntent($manager, UploadIntentState::Declared, claimed: false);
        }

        $this->declareVersionOf(Uuid::generate());

        $this->assertProblem(Response::HTTP_TOO_MANY_REQUESTS, 'rate-limited');
    }

    #[Test]
    public function anIntentDeclaredByAManagerIsStillCommittedOnceDemotedToEditorAndRefusedOnceAViewer(): void
    {
        $manager = $this->seat([Role::MANAGER->value]);
        $bytes = '0123456789';

        $ofTheEditor = $this->declaredVersionOf($this->plantReadyUploadOf($manager));
        $ofTheViewer = $this->declaredVersionOf($this->plantReadyUploadOf($manager));

        $this->demote($manager, Role::EDITOR);
        $this->put($ofTheEditor, $bytes);
        $this->assertStatus(Response::HTTP_CREATED);

        $this->demote($manager, Role::VIEWER);
        $this->put($ofTheViewer, $bytes);
        $this->assertStatus(Response::HTTP_FORBIDDEN);
    }

    private function plantForeign(string $standing): string
    {
        if ('received' === $standing) {
            return $this->plantVersion(DocumentState::Received);
        }

        $foreign = $this->plantReadyUploadOf(Uuid::generate());

        match ($standing) {
            'ready with its slot taken' => $this->plantVersion(DocumentState::Ready, $foreign),
            'in a closed series' => $this->closeSeries($foreign),
            default => null,
        };

        return $foreign;
    }

    /**
     * The problem as answered, minus the two members that name the request rather than the refusal.
     *
     * @return array<string, mixed>
     */
    private function answerWithoutItsRequestId(): array
    {
        $answer = $this->answer();
        unset($answer['instance'], $answer['correlation-id']);

        return $answer;
    }

    private function declaredVersionOf(string $predecessorId): string
    {
        $this->declareVersionOf($predecessorId);
        $this->assertStatus(Response::HTTP_CREATED);

        return $this->declaredIntent();
    }

    private function demote(string $userId, Role $role): void
    {
        OwnerConnection::beside($this->connection())->executeStatement(
            'UPDATE membership SET roles = CAST(:roles AS json) WHERE user_id = CAST(:id AS uuid)',
            ['roles' => (string) \json_encode([$role->value]), 'id' => $userId],
        );
        $this->reseatSessionFromStoredIdentity($this->client, $userId);
    }

    private function put(string $intentId, string $bytes): void
    {
        $this->client->request(
            Request::METHOD_PUT,
            '/api/v1/documents/uploads/' . $intentId . '/content?filename=v2.pdf',
            server: ['CONTENT_TYPE' => 'application/octet-stream', 'CONTENT_LENGTH' => (string) \strlen($bytes)],
            content: $bytes,
        );
    }
}
