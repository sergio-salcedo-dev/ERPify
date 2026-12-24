<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Iam\Preferences;

use Erpify\Iam\Preferences\Infrastructure\Controller\GetMyPreferencesController;
use Erpify\Iam\Preferences\Infrastructure\Controller\PutMyPreferencesController;
use Erpify\Iam\Preferences\Infrastructure\Http\UpdateMyPreferencesRequest;
use Erpify\Iam\Preferences\Infrastructure\Http\UserPreferencesResourceMapper;
use Erpify\Iam\Preferences\Infrastructure\Persistence\Doctrine\DoctrineUserPreferencesRepository;
use Erpify\Tests\Functional\AuthenticatesFunctionalRequests;
use JsonException;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The two self-service routes end to end: the firewall, the strict payload mapping, the lazily created row
 * and the cache directives a per-person answer must carry.
 *
 * @internal
 */
#[CoversClass(GetMyPreferencesController::class)]
#[CoversClass(PutMyPreferencesController::class)]
#[CoversClass(UpdateMyPreferencesRequest::class)]
#[CoversClass(UserPreferencesResourceMapper::class)]
#[CoversClass(DoctrineUserPreferencesRepository::class)]
final class MyPreferencesFunctionalTest extends WebTestCase
{
    use AuthenticatesFunctionalRequests;

    private const string PATH = '/api/v1/me/preferences';

    private KernelBrowser $client;

    #[Override]
    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
        $this->deletePreferenceRows();
    }

    protected function tearDown(): void
    {
        $this->deletePreferenceRows();
        parent::tearDown();
    }

    #[DataProvider('bothVerbs')]
    public function testAnAnonymousCallerIsRefused(string $method): void
    {
        $this->send($method, ['theme' => 'dark']);

        $this->assertSame(Response::HTTP_UNAUTHORIZED, $this->client->getResponse()->getStatusCode(), (string) $this->client->getResponse()->getContent());
        $this->assertSame(0, $this->rowCount());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function bothVerbs(): iterable
    {
        yield 'read' => [Request::METHOD_GET];
        yield 'write' => [Request::METHOD_PUT];
    }

    public function testAPersonWhoNeverChoseReadsTheDefaultAndNoRowIsCreated(): void
    {
        $this->authenticateClient($this->client);

        $this->send(Request::METHOD_GET);

        $this->assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode(), (string) $this->client->getResponse()->getContent());
        $this->assertSame(['data' => ['theme' => 'system']], $this->json());
        $this->assertSame(0, $this->rowCount());
    }

    public function testAWriteIsReadBackAndRepeatingItChangesNothing(): void
    {
        $this->authenticateClient($this->client);

        $this->send(Request::METHOD_PUT, ['theme' => 'dark']);
        $this->assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode(), (string) $this->client->getResponse()->getContent());
        $this->assertSame(['data' => ['theme' => 'dark']], $this->json());
        $first = $this->rows();

        $this->send(Request::METHOD_PUT, ['theme' => 'dark']);
        $this->assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode(), (string) $this->client->getResponse()->getContent());
        $this->assertSame($first, $this->rows(), 'an identical write leaves the one row byte for byte');

        $this->send(Request::METHOD_GET);
        $this->assertSame(['data' => ['theme' => 'dark']], $this->json());
    }

    public function testALaterWriteReplacesTheChoiceInTheSameRow(): void
    {
        $this->authenticateClient($this->client);

        $this->send(Request::METHOD_PUT, ['theme' => 'dark']);
        $this->send(Request::METHOD_PUT, ['theme' => 'light']);

        $rows = $this->rows();
        $this->assertCount(1, $rows);
        $this->assertSame('light', $rows[0]['theme'] ?? null);
    }

    public function testOnePersonsChoiceIsNotAnothers(): void
    {
        $this->authenticateClient($this->client);
        $this->send(Request::METHOD_PUT, ['theme' => 'dark']);

        $this->authenticateAdminClient($this->client);
        $this->send(Request::METHOD_GET);

        $this->assertSame(['data' => ['theme' => 'system']], $this->json());
    }

    /**
     * @param array<string, mixed> $payload
     */
    #[DataProvider('provideAPayloadOutsideTheContractIsRefusedAndNothingIsStoredCases')]
    public function testAPayloadOutsideTheContractIsRefusedAndNothingIsStored(array $payload): void
    {
        $this->authenticateClient($this->client);

        $this->send(Request::METHOD_PUT, $payload);

        $this->assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $this->client->getResponse()->getStatusCode(), (string) $this->client->getResponse()->getContent());
        $this->assertSame(
            'application/problem+json',
            $this->client->getResponse()->headers->get('Content-Type'),
        );
        $this->assertSame(0, $this->rowCount());
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function provideAPayloadOutsideTheContractIsRefusedAndNothingIsStoredCases(): iterable
    {
        yield 'a theme that does not exist' => [['theme' => 'sepia']];
        yield 'the right theme in the wrong case' => [['theme' => 'DARK']];
        yield 'an empty theme' => [['theme' => '']];
        yield 'no theme at all' => [[]];
        yield 'a theme that is not a string' => [['theme' => 7]];
        yield 'a member the contract does not know' => [['theme' => 'dark', 'language' => 'es']];
        yield 'somebody else named in the body' => [['theme' => 'dark', 'userId' => '0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5b']];
    }

    #[DataProvider('bothVerbs')]
    public function testThePerPersonAnswerIsNeverSharedByACache(string $method): void
    {
        $this->authenticateClient($this->client);

        $this->send($method, ['theme' => 'dark']);

        $cacheControl = (string) $this->client->getResponse()->headers->get('Cache-Control');
        $this->assertStringContainsString('private', $cacheControl);
        $this->assertStringContainsString('max-age=0', $cacheControl);
        $this->assertStringNotContainsString('public', $cacheControl);
    }

    /**
     * @param array<string, mixed>|null $payload
     */
    private function send(string $method, ?array $payload = null): void
    {
        $this->client->request(
            $method,
            self::PATH,
            server: ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'],
            content: Request::METHOD_GET === $method ? null : \json_encode($payload ?? [], JSON_THROW_ON_ERROR | JSON_FORCE_OBJECT),
        );
    }

    /**
     * @throws JsonException
     *
     * @return array<mixed>
     */
    private function json(): array
    {
        $decoded = \json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertIsArray($decoded);

        return $decoded;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function rows(): array
    {
        return $this->functionalConnection()->fetchAllAssociative(
            'SELECT id, user_id, theme, created_at, updated_at FROM iam_user_preferences ORDER BY id',
        );
    }

    private function rowCount(): int
    {
        return \count($this->rows());
    }

    private function deletePreferenceRows(): void
    {
        $this->functionalConnection()->executeStatement('DELETE FROM iam_user_preferences');
    }
}
