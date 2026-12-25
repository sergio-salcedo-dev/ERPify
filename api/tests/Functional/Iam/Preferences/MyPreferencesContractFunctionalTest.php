<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Iam\Preferences;

use Erpify\Iam\Preferences\Infrastructure\Controller\GetMyPreferencesController;
use Erpify\Iam\Preferences\Infrastructure\Controller\PutMyPreferencesController;
use Erpify\Iam\Preferences\Infrastructure\Http\UpdateMyPreferencesRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * What the two self-service routes refuse: a caller without a session, a verb they do not serve, a body that is
 * not JSON and every payload outside the contract. Nothing is stored by any of them.
 *
 * @internal
 */
#[CoversClass(GetMyPreferencesController::class)]
#[CoversClass(PutMyPreferencesController::class)]
#[CoversClass(UpdateMyPreferencesRequest::class)]
final class MyPreferencesContractFunctionalTest extends WebTestCase
{
    use DrivesMyPreferencesRoutes;

    #[DataProvider('provideAnAnonymousCallerIsRefusedCases')]
    public function testAnAnonymousCallerIsRefused(string $method): void
    {
        $this->send($method, ['theme' => 'dark']);

        $this->assertStatus(Response::HTTP_UNAUTHORIZED);
        $this->assertSame(0, $this->rowCount());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideAnAnonymousCallerIsRefusedCases(): iterable
    {
        yield 'read' => [Request::METHOD_GET];
        yield 'write' => [Request::METHOD_PUT];
    }

    public function testNoVerbButReadAndReplaceIsServed(): void
    {
        $this->authenticateClient($this->client);

        foreach ([Request::METHOD_POST, Request::METHOD_PATCH, Request::METHOD_DELETE] as $method) {
            $this->send($method, ['theme' => 'dark']);
            $this->assertStatus(Response::HTTP_METHOD_NOT_ALLOWED);
        }

        $this->assertSame(0, $this->rowCount());
    }

    public function testABodyThatIsNotJsonIsRefusedAndNothingIsStored(): void
    {
        $this->authenticateClient($this->client);

        $this->client->request(
            Request::METHOD_PUT,
            self::PATH,
            server: ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'],
            content: '{"theme": "dark"',
        );

        $this->assertStatus(Response::HTTP_BAD_REQUEST);
        $this->assertSame(0, $this->rowCount());
    }

    /**
     * The request object marks an absent member with a byte no JSON document can carry. A body that tries is not
     * JSON, so it is refused before anything reads the marker as "absent".
     */
    public function testTheMarkOfAnAbsentMemberCannotBeSentByARequest(): void
    {
        $this->authenticateClient($this->client);

        $this->client->request(
            Request::METHOD_PUT,
            self::PATH,
            server: ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'],
            content: "{\"theme\": \"\xFF\", \"language\": \"es\"}",
        );

        $this->assertStatus(Response::HTTP_BAD_REQUEST);
        $this->assertSame(0, $this->rowCount());
    }

    /**
     * @param array<string, mixed> $payload
     */
    #[DataProvider('provideAPayloadOutsideTheContractIsRefusedAndNothingIsStoredCases')]
    public function testAPayloadOutsideTheContractIsRefusedAndNothingIsStored(array $payload): void
    {
        $this->authenticateClient($this->client);

        $this->send(Request::METHOD_PUT, $payload);

        $this->assertStatus(Response::HTTP_UNPROCESSABLE_ENTITY);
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
        yield 'nothing chosen at all' => [[]];
        yield 'a theme that is not a string' => [['theme' => 7]];
        // `null` is what a read answers for "nothing stored"; it is never something to store.
        yield 'a null theme' => [['theme' => null]];
        yield 'a list for a theme' => [['theme' => []]];
        yield 'an object for a theme' => [['theme' => ['value' => 'dark']]];
        yield 'a null theme beside a language that is right' => [['theme' => null, 'language' => 'es']];
        yield 'an empty theme beside a language that is right' => [['theme' => '', 'language' => 'es']];
        yield 'an unknown theme beside a language that is right' => [['theme' => 'sepia', 'language' => 'es']];
        yield 'a language the application does not speak' => [['language' => 'fr']];
        yield 'the right language in the wrong case' => [['language' => 'ES']];
        yield 'a regional tag' => [['language' => 'es-ES']];
        yield 'an empty language' => [['language' => '']];
        yield 'a null language' => [['language' => null]];
        yield 'a null language beside a theme that is right' => [['theme' => 'dark', 'language' => null]];
        yield 'a language that is not a string' => [['language' => 1]];
        yield 'a list for a language' => [['language' => ['es']]];
        yield 'a member the contract does not know' => [['theme' => 'dark', 'density' => 'compact']];
        yield 'somebody else named in the body' => [
            ['theme' => 'dark', 'userId' => '0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5b'],
        ];
    }
}
