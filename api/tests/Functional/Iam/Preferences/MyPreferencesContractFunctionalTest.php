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
        yield 'no theme at all' => [[]];
        yield 'a theme that is not a string' => [['theme' => 7]];
        // `null` is what a read answers for "nothing stored"; it is never something to store.
        yield 'a null theme' => [['theme' => null]];
        yield 'a list for a theme' => [['theme' => []]];
        yield 'an object for a theme' => [['theme' => ['value' => 'dark']]];
        yield 'a member the contract does not know' => [['theme' => 'dark', 'language' => 'es']];
        yield 'somebody else named in the body' => [
            ['theme' => 'dark', 'userId' => '0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5b'],
        ];
    }
}
