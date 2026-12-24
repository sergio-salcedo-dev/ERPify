<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Documents\Document;

use Erpify\Documents\Document\Domain\DocumentState;
use Erpify\Tests\Functional\AuthenticatesFunctionalRequests;
use Erpify\Tests\Support\Dig;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\HttpFoundation\Request;

/**
 * The new-version declare as a functional test drives it: a caller seated with a role set of its own, a predecessor
 * that caller uploaded or somebody else did, the request, and what it left behind.
 *
 * @phpstan-require-extends \Symfony\Bundle\FrameworkBundle\Test\WebTestCase
 */
trait DrivesVersionDeclares
{
    use AuthenticatesFunctionalRequests;
    use PlantsVersionSeries;

    private KernelBrowser $client;

    /**
     * Seats a caller holding exactly `$roles` — one identity per role set, so a row left by one case never lends its
     * roles to the next — and returns its id.
     *
     * @param list<string> $roles
     */
    private function seat(array $roles): string
    {
        $email = 'version-declare-' . \strtolower(\implode('-', $roles)) . '@erpify.test';
        $this->authenticateAs($this->client, $email, $roles);

        return $this->stringOf($this->connection()->fetchOne(
            'SELECT id FROM identity_user WHERE email = :email',
            ['email' => $email],
        ));
    }

    private function plantReadyUploadOf(string $uploaderId): string
    {
        return $this->plantVersion(DocumentState::Ready, uploaderId: $uploaderId);
    }

    private function closeSeries(string $seriesId): void
    {
        $this->connection()->executeStatement(
            'UPDATE document_series SET closed_at = NOW() WHERE id = CAST(:id AS UUID)',
            ['id' => $seriesId],
        );
    }

    /**
     * @param array<string, mixed> $extra
     */
    private function declareVersionOf(string $predecessorId, array $extra = []): void
    {
        $this->post('/api/v1/documents/' . $predecessorId . '/versions', [
            'size' => 10,
            'retentionReason' => 'technical-file',
            'legalBasis' => 'contract',
            ...$extra,
        ]);
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function post(string $uri, array $payload): void
    {
        $this->client->request(
            Request::METHOD_POST,
            $uri,
            server: ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'],
            content: (string) \json_encode($payload),
        );
    }

    private function get(string $uri): void
    {
        $this->client->request(Request::METHOD_GET, $uri, server: ['HTTP_ACCEPT' => 'application/json']);
    }

    /**
     * The id of the intent the last declare answered, removed after the test.
     */
    private function declaredIntent(): string
    {
        $intentId = Dig::string($this->answer(), 'data', 'id');
        $this->forgetAfterTest($intentId);

        return $intentId;
    }

    private function assertStatus(int $expected): void
    {
        $this->assertSame($expected, $this->client->getResponse()->getStatusCode(), $this->body());
    }

    private function assertProblem(int $status, string $type): void
    {
        $this->assertStatus($status);
        $this->assertSame($type, $this->answer()['type'] ?? null);
    }

    /**
     * @return array<string, mixed>
     */
    private function answer(): array
    {
        $decoded = \json_decode($this->body(), true);
        $this->assertIsArray($decoded);

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }

    private function body(): string
    {
        return (string) $this->client->getResponse()->getContent();
    }

    private function intentsNaming(string $predecessorId): int
    {
        return $this->intOf($this->connection()->fetchOne(
            'SELECT COUNT(*) FROM upload_intent WHERE predecessor_id = CAST(:id AS UUID)',
            ['id' => $predecessorId],
        ));
    }
}
