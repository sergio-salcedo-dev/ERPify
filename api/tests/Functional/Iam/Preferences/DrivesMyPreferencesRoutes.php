<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Iam\Preferences;

use Erpify\Tests\Functional\AuthenticatesFunctionalRequests;
use JsonException;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\HttpFoundation\Request;

/**
 * Drives the two self-service routes over a real kernel: a signed-in client, an empty preferences table before
 * and after each test, and the suite's clock restored.
 */
trait DrivesMyPreferencesRoutes
{
    use AuthenticatesFunctionalRequests;
    use ReadsPreferenceRows;
    use TravelsThroughTime;

    private const string PATH = '/api/v1/me/preferences';

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
        $this->deletePreferenceRows();
    }

    protected function tearDown(): void
    {
        $this->deletePreferenceRows();
        $this->returnToTheSuiteInstant();
        parent::tearDown();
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
            content: Request::METHOD_GET === $method
                ? null
                : \json_encode($payload ?? [], JSON_THROW_ON_ERROR | JSON_FORCE_OBJECT),
        );
    }

    private function assertStatus(int $expected): void
    {
        $response = $this->client->getResponse();

        $this->assertSame($expected, $response->getStatusCode(), (string) $response->getContent());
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
            'SELECT id, user_id, theme, language, created_at, updated_at FROM iam_user_preferences ORDER BY id',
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
