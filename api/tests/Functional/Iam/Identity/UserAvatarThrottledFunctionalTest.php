<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Iam\Identity;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Erpify\Iam\Identity\Infrastructure\Controller\UserAvatarDeleteController;
use Erpify\Iam\Identity\Infrastructure\Controller\UserAvatarGetController;
use Erpify\Iam\Identity\Infrastructure\Controller\UserAvatarPutController;
use Erpify\Shared\Images\Infrastructure\Http\ImageRequestThrottle;
use Erpify\Shared\Uuid\Domain\Uuid;
use Erpify\Tests\Functional\AuthenticatesFunctionalRequests;
use Erpify\Tests\Support\Database\OwnerConnection;
use Erpify\Tests\Support\Dig;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use ReflectionProperty;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;

/**
 * The write and read budgets, hit through the REAL avatar routes: once an identity has spent
 * `image_write_per_identity_route` on a route, its next `PUT` or `DELETE` there is a `429 rate-limited` with
 * `Retry-After`, and it is refused BEFORE anything is read or written — the user still holds the avatar they held, no
 * `image` row appears, no audit row is written and nothing is queued; the read budget refuses the owner `GET` the same
 * way. The throttle's own behaviour is route-agnostic and pinned in its unit test; what this holds is that each
 * controller actually spends it, and spends it ahead of the body.
 *
 * The budget is keyed per route, so each route's bucket is spent separately and reset afterwards: the limiter pool
 * outlives the test. The functional user acts on their own identity, which is the only one an avatar write accepts.
 *
 * @internal
 */
#[CoversClass(UserAvatarPutController::class)]
#[CoversClass(UserAvatarDeleteController::class)]
#[CoversClass(UserAvatarGetController::class)]
#[CoversClass(ImageRequestThrottle::class)]
final class UserAvatarThrottledFunctionalTest extends WebTestCase
{
    use AuthenticatesFunctionalRequests;

    private const string PUT_ROUTE = 'backoffice_user_avatar_set';

    private const string DELETE_ROUTE = 'backoffice_user_avatar_remove';

    private const string GET_ROUTE = 'backoffice_user_avatar_get';

    private KernelBrowser $client;

    private string $userId = '';

    private ?string $held = null;

    /** @var array<string, RateLimiterFactoryInterface> the limiter keys spent, reset in the teardown */
    private array $spentKeys = [];

    #[Override]
    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
        $this->authenticateClient($this->client);
        $this->userId = $this->ownId();
        $this->held = Uuid::generate();
        $this->connection()->executeStatement(
            'UPDATE identity_user SET avatar_image_id = ? WHERE id = ?',
            [$this->held, $this->userId],
        );
    }

    protected function tearDown(): void
    {
        foreach ($this->spentKeys as $key => $limiter) {
            $limiter->create($key)->reset();
        }

        if ('' !== $this->userId) {
            $this->connection()->executeStatement(
                'UPDATE identity_user SET avatar_image_id = NULL WHERE id = ?',
                [$this->userId],
            );
            $this->connection()->executeStatement('DELETE FROM audit_log WHERE resource_id = ?', [$this->userId]);
        }

        parent::tearDown();
    }

    #[Test]
    #[DataProvider('provideASpentWriteBudgetIsA429WithRetryAfterAndNothingIsTouchedCases')]
    public function aSpentWriteBudgetIsA429WithRetryAfterAndNothingIsTouched(
        string $method,
        string $route,
        string $length,
    ): void {
        $this->spendTheBudgetOn('images.write', $route, 'limiter.image_write_per_identity_route');
        $images = $this->rows('SELECT COUNT(*) FROM image');
        $auditRows = "SELECT COUNT(*) FROM audit_log WHERE resource_id = '" . $this->userId . "'";
        $audit = $this->rows($auditRows);

        $png = (string) \file_get_contents(\dirname(__DIR__, 3) . '/Fixtures/Images/valid.png');
        $this->assertNotSame('', $png, 'the fixture exists, so a PUT that read it would store an image');

        // A body whose declared length is missing or wrong is a 411 the moment anything reads it: answering 429
        // instead is the only way to tell that the budget was spent BEFORE the body was looked at.
        $declared = match ($length) {
            'exact' => ['CONTENT_LENGTH' => (string) \strlen($png)],
            'wrong' => ['CONTENT_LENGTH' => (string) (\strlen($png) + 7)],
            default => [],
        };
        $this->client->request(
            $method,
            '/api/v1/backoffice/users/' . $this->userId . '/avatar',
            server: 'PUT' === $method ? ['CONTENT_TYPE' => 'image/png'] + $declared : [],
            content: 'PUT' === $method ? $png : null,
        );

        $this->assertRefusedAsRateLimited();
        $this->assertSame($this->held, $this->heldBy(), 'the user still holds the avatar they held');
        $this->assertSame($images, $this->rows('SELECT COUNT(*) FROM image'), 'no image row: the body was not read');
        $this->assertSame($audit, $this->rows($auditRows), 'nothing audited');
        $this->assertSame([], $this->queued(), 'nothing was queued');
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function provideASpentWriteBudgetIsA429WithRetryAfterAndNothingIsTouchedCases(): iterable
    {
        yield 'PUT' => ['PUT', self::PUT_ROUTE, 'exact'];

        yield 'PUT declaring no length' => ['PUT', self::PUT_ROUTE, 'none'];

        yield 'PUT declaring the wrong length' => ['PUT', self::PUT_ROUTE, 'wrong'];

        yield 'DELETE' => ['DELETE', self::DELETE_ROUTE, 'none'];
    }

    #[Test]
    public function aSpentReadBudgetRefusesTheOwnerRouteBeforeAnythingIsLookedUp(): void
    {
        $this->spendTheBudgetOn('images.read', self::GET_ROUTE, 'limiter.image_read_per_identity_route');

        $this->client->request('GET', '/api/v1/backoffice/users/' . $this->userId . '/avatar');

        $this->assertRefusedAsRateLimited();
    }

    private function assertRefusedAsRateLimited(): void
    {
        $response = $this->client->getResponse();
        $this->assertSame(
            Response::HTTP_TOO_MANY_REQUESTS,
            $response->getStatusCode(),
            (string) $response->getContent(),
        );
        $this->assertGreaterThan(0, (int) $response->headers->get('Retry-After'), 'Retry-After on the refusal');
        $this->assertSame('rate-limited', Dig::string(\json_decode((string) $response->getContent(), true), 'type'));
    }

    private function ownId(): string
    {
        $actor = $this->connection()->fetchOne(
            'SELECT id FROM identity_user WHERE email = ?',
            [self::FUNCTIONAL_USER_EMAIL],
        );
        $this->assertIsString($actor);

        return $actor;
    }

    /**
     * Spends the bucket of the seated identity on one route to exhaustion, through the limiter the throttle consumes
     * and under the key it derives, so the next request on that route is the one over budget.
     */
    private function spendTheBudgetOn(string $budget, string $route, string $limiterService): void
    {
        $throttle = self::getContainer()->get(ImageRequestThrottle::class);
        $this->assertInstanceOf(ImageRequestThrottle::class, $throttle);
        // The secret the throttle itself was built with, so the key spent here is the key it derives.
        $secret = (new ReflectionProperty($throttle, 'secret'))->getValue($throttle);
        $this->assertIsString($secret);

        $limiterFactory = self::getContainer()->get($limiterService);
        $this->assertInstanceOf(RateLimiterFactoryInterface::class, $limiterFactory);
        $key = ImageRequestThrottle::keyFor($budget, $this->userId, $route, $secret);
        $this->spentKeys[$key] = $limiterFactory;
        $limiter = $limiterFactory->create($key);

        for ($spent = 0; $spent < 10_000; ++$spent) {
            if (!$limiter->consume()->isAccepted()) {
                return;
            }
        }

        $this->fail('the budget never ran out');
    }

    /**
     * @return list<object> what the in-memory `async` transport was handed since the container booted
     */
    private function queued(): array
    {
        $transport = self::getContainer()->get('messenger.transport.async');
        $this->assertInstanceOf(InMemoryTransport::class, $transport);

        $messages = [];

        foreach ($transport->getSent() as $envelope) {
            $messages[] = $envelope->getMessage();
        }

        return $messages;
    }

    private function heldBy(): ?string
    {
        $held = $this->connection()->fetchOne(
            'SELECT avatar_image_id FROM identity_user WHERE id = ?',
            [$this->userId],
        );

        return \is_string($held) ? $held : null;
    }

    private function rows(string $sql): int
    {
        // The owner's: a role the policies hold counts no row of a person or of another organization.
        $count = OwnerConnection::beside($this->connection())->fetchOne($sql);

        return \is_numeric($count) ? (int) $count : -1;
    }

    private function connection(): Connection
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $this->assertInstanceOf(EntityManagerInterface::class, $entityManager);

        return $entityManager->getConnection();
    }
}
