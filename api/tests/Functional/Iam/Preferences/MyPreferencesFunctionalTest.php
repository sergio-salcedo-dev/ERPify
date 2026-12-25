<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Iam\Preferences;

use Erpify\Iam\Preferences\Infrastructure\Controller\GetMyPreferencesController;
use Erpify\Iam\Preferences\Infrastructure\Controller\PutMyPreferencesController;
use Erpify\Iam\Preferences\Infrastructure\Http\UserPreferencesResourceMapper;
use Erpify\Iam\Preferences\Infrastructure\Persistence\Doctrine\DoctrineUserPreferencesRepository;
use Erpify\Shared\Clock\Domain\SystemClock;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * What a signed-in person reads and writes through the two self-service routes: the lazily created row, the
 * difference between nothing stored and a stored default, the stamp, and the cache directives a per-person
 * answer must carry.
 *
 * @internal
 */
#[CoversClass(GetMyPreferencesController::class)]
#[CoversClass(PutMyPreferencesController::class)]
#[CoversClass(UserPreferencesResourceMapper::class)]
#[CoversClass(DoctrineUserPreferencesRepository::class)]
final class MyPreferencesFunctionalTest extends WebTestCase
{
    use DrivesMyPreferencesRoutes;

    public function testAPersonWhoNeverChoseReadsNothingStoredAndNoRowIsCreated(): void
    {
        $this->authenticateClient($this->client);

        $this->send(Request::METHOD_GET);

        $this->assertStatus(Response::HTTP_OK);
        $this->assertSame(['data' => ['theme' => null, 'language' => null]], $this->json());
        $this->assertSame(0, $this->rowCount());
    }

    public function testAPersonWhoChoseSystemReadsSystemNotNothing(): void
    {
        $this->authenticateClient($this->client);
        $this->send(Request::METHOD_PUT, ['theme' => 'system']);

        $this->send(Request::METHOD_GET);

        $this->assertSame(['data' => ['theme' => 'system', 'language' => null]], $this->json());
        $this->assertSame(1, $this->rowCount());
    }

    public function testAWriteIsReadBackAndRepeatingItLaterChangesNothing(): void
    {
        $this->authenticateClient($this->client);

        $this->send(Request::METHOD_PUT, ['theme' => 'dark']);
        $this->assertStatus(Response::HTTP_OK);
        $this->assertSame(['data' => ['theme' => 'dark', 'language' => null]], $this->json());
        $first = $this->rows();

        // Later, so "changes nothing" covers the stamp too: an identical write at another instant must not
        // move `updated_at`.
        $this->travel('PT1H');
        $this->send(Request::METHOD_PUT, ['theme' => 'dark']);
        $this->assertStatus(Response::HTTP_OK);
        $this->assertSame($first, $this->rows(), 'an identical write leaves the one row byte for byte');

        $this->send(Request::METHOD_GET);
        $this->assertSame(['data' => ['theme' => 'dark', 'language' => null]], $this->json());
    }

    public function testAChangedWriteReplacesTheChoiceAndStampsTheRowAtTheInstantItWasMade(): void
    {
        $this->authenticateClient($this->client);
        $this->send(Request::METHOD_PUT, ['theme' => 'dark']);
        $created = $this->onlyRow($this->rows());

        $this->travel('PT1H');
        $this->send(Request::METHOD_PUT, ['theme' => 'light']);

        $changed = $this->onlyRow($this->rows());
        $this->assertSame($created['id'], $changed['id']);
        $this->assertSame($created['created_at'], $changed['created_at']);
        $this->assertSame('light', $changed['theme'] ?? null);
        $this->assertSame(
            SystemClock::now()->format('Y-m-d H:i:s'),
            $changed['updated_at'],
            'the stamp is the instant of the change',
        );
    }

    public function testALanguageAloneIsStoredAndTheThemeStaysUnchosen(): void
    {
        $this->authenticateClient($this->client);

        $this->send(Request::METHOD_PUT, ['language' => 'es']);
        $this->assertStatus(Response::HTTP_OK);
        $this->assertSame(['data' => ['theme' => null, 'language' => 'es']], $this->json());

        $this->send(Request::METHOD_GET);
        $this->assertSame(
            ['data' => ['theme' => null, 'language' => 'es']],
            $this->json(),
            'a theme nobody chose is not turned into a stored one by choosing a language',
        );
    }

    public function testEachPreferenceIsWrittenWithoutTouchingTheOther(): void
    {
        $this->authenticateClient($this->client);

        $this->send(Request::METHOD_PUT, ['theme' => 'dark']);
        $this->send(Request::METHOD_PUT, ['language' => 'es']);
        $this->assertSame(['data' => ['theme' => 'dark', 'language' => 'es']], $this->json());

        $this->send(Request::METHOD_PUT, ['theme' => 'light']);
        $this->assertSame(['data' => ['theme' => 'light', 'language' => 'es']], $this->json());

        $this->send(Request::METHOD_PUT, ['theme' => 'system', 'language' => 'en']);
        $this->assertSame(['data' => ['theme' => 'system', 'language' => 'en']], $this->json());
        $this->assertSame(1, $this->rowCount());
    }

    public function testChangingTheLanguageStampsTheRowAndRepeatingItDoesNot(): void
    {
        $this->authenticateClient($this->client);
        $this->send(Request::METHOD_PUT, ['theme' => 'dark']);

        $this->travel('PT1H');
        $this->send(Request::METHOD_PUT, ['language' => 'es']);
        $changed = $this->onlyRow($this->rows());
        $this->assertSame(SystemClock::now()->format('Y-m-d H:i:s'), $changed['updated_at']);

        $this->travel('PT1H');
        $this->send(Request::METHOD_PUT, ['language' => 'es']);
        $this->assertSame($changed, $this->onlyRow($this->rows()));
    }

    public function testOnePersonsChoiceIsNotAnothers(): void
    {
        $this->authenticateClient($this->client);
        $this->send(Request::METHOD_PUT, ['theme' => 'dark']);

        $this->authenticateAdminClient($this->client);
        $this->send(Request::METHOD_GET);

        $this->assertSame(['data' => ['theme' => null, 'language' => null]], $this->json());
    }

    #[DataProvider('provideThePerPersonAnswerIsNeverSharedByACacheCases')]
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
     * @return iterable<string, array{string}>
     */
    public static function provideThePerPersonAnswerIsNeverSharedByACacheCases(): iterable
    {
        yield 'read' => [Request::METHOD_GET];
        yield 'write' => [Request::METHOD_PUT];
    }
}
