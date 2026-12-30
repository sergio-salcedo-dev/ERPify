<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Iam\Identity;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Erpify\Iam\Identity\Application\FulfilIdentityErasure;
use Erpify\Iam\Identity\Infrastructure\Controller\UserAvatarDeleteController;
use Erpify\Iam\Identity\Infrastructure\Controller\UserAvatarPutController;
use Erpify\Iam\Identity\Infrastructure\Http\AvatarWriteRefusalAuditListener;
use Erpify\Shared\Audit\Application\AuditActorAnonymiser;
use Erpify\Shared\Audit\Application\PersonResourceReferences;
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
use Symfony\Component\RateLimiter\LimiterInterface;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;

/**
 * An avatar write aimed at an id that is not the caller's, through the REAL routes: the `403 avatar-owner-only` leaves
 * exactly one committed `security` row authored by the caller, with no resource and nothing of the target in it, and
 * the caller's write budget on that route is spent before the row is written — so a caller over budget is a `429`
 * that writes none.
 *
 * The target is an id no identity holds, or no id at all: the answer and the row are the same either way, which is
 * what shows nothing was looked up. Rows are read from a SECOND connection, which sees only what committed.
 *
 * Every case commits, and the limiter pool outlives the test, so the rows and both routes' buckets are cleared around
 * each case.
 *
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 */
#[CoversClass(UserAvatarPutController::class)]
#[CoversClass(UserAvatarDeleteController::class)]
#[CoversClass(AvatarWriteRefusalAuditListener::class)]
#[CoversClass(ImageRequestThrottle::class)]
final class UserAvatarRefusedWriteFunctionalTest extends WebTestCase
{
    use AuthenticatesFunctionalRequests;

    private const string PUT_ROUTE = 'backoffice_user_avatar_set';

    private const string DELETE_ROUTE = 'backoffice_user_avatar_remove';

    private const string ACTION = 'USER_AVATAR_WRITE_REFUSED';

    private KernelBrowser $client;

    private Connection $outside;

    private string $userId = '';

    #[Override]
    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
        $this->authenticateClient($this->client);
        $this->outside = OwnerConnection::openBeside($this->connection());
        $this->userId = $this->ownId();
        $this->clear();
    }

    protected function tearDown(): void
    {
        if ('' !== $this->userId) {
            $this->clear();
        }

        if (isset($this->outside)) {
            $this->outside->close();
        }

        parent::tearDown();
    }

    #[Test]
    #[DataProvider('provideARefusalLeavesOneCommittedRowOfTheCallerNamingNoTargetCases')]
    public function aRefusalLeavesOneCommittedRowOfTheCallerNamingNoTarget(
        string $method,
        string $route,
        string $target,
    ): void {
        $images = $this->scalar('SELECT COUNT(*) FROM image');

        $this->write($method, $target);

        $this->assertRefusedAs(Response::HTTP_FORBIDDEN, 'avatar-owner-only');
        $rows = OwnerConnection::beside($this->outside)->fetchAllNumeric(
            'SELECT level, actor_type, actor_id, resource_type, resource_id, metadata::text, actor_erased, '
            . 'resource_erased FROM audit_log WHERE action = ?',
            [self::ACTION],
        );
        // One committed row for the one refusal: the caller authored it, it has no resource because the target is
        // unverified input, and its metadata is the route name alone.
        $this->assertSame(
            [['security', 'user', $this->userId, null, null, '{"route": "' . $route . '"}', false, false]],
            $rows,
        );
        $this->assertStringNotContainsStringIgnoringCase($target, (string) \json_encode($rows));
        $this->assertSame($images, $this->scalar('SELECT COUNT(*) FROM image'), 'the body was not read');
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function provideARefusalLeavesOneCommittedRowOfTheCallerNamingNoTargetCases(): iterable
    {
        $nobody = '2e6d865c-17b0-476a-85f2-037bf6d3b3dc';

        yield 'PUT on an id nobody holds' => ['PUT', self::PUT_ROUTE, $nobody];

        yield 'DELETE on an id nobody holds' => ['DELETE', self::DELETE_ROUTE, $nobody];

        yield 'PUT on a malformed id' => ['PUT', self::PUT_ROUTE, 'not-a-uuid'];

        yield 'DELETE on a malformed id' => ['DELETE', self::DELETE_ROUTE, 'not-a-uuid'];
    }

    /**
     * The detective control over the trail's person axis lists the ids `User` and `UserAvatar` rows still hold and
     * reports those no identity backs. A refusal names an id the caller chose, so it must be in neither list; it is
     * the caller's own row instead, which the actor-axis erasure matches.
     */
    #[Test]
    public function aRefusalAddsNoPersonReferenceForTheReconcilerAndIsWithinTheActorErasure(): void
    {
        $target = Uuid::generate();
        $references = self::getContainer()->get(PersonResourceReferences::class);
        $this->assertInstanceOf(PersonResourceReferences::class, $references);
        $anonymiser = self::getContainer()->get(AuditActorAnonymiser::class);
        $this->assertInstanceOf(AuditActorAnonymiser::class, $anonymiser);
        $authored = $anonymiser->trailOf($this->userId)->rows;

        $this->write('PUT', $target);

        $this->assertRefusedAs(Response::HTTP_FORBIDDEN, 'avatar-owner-only');

        foreach ([FulfilIdentityErasure::SUBJECT_RESOURCE_TYPE, FulfilIdentityErasure::AVATAR_RESOURCE_TYPE] as $type) {
            $this->assertNotContains($target, $references->unerasedIdsOfType($type), $type);
        }

        $this->assertSame(
            $authored + 1,
            $anonymiser->trailOf($this->userId)->rows,
            "the caller's erasure reaches the row",
        );
    }

    /**
     * The in-memory limiter pool of the test kernel is emptied before every request but the first, so each case
     * primes the window through the limiter itself, under the key the throttle derives, and sends ONE request: with
     * one token left the refusal is the 403 and its row, and with none it is the throttle's 429 and no row. The count
     * across requests is pinned on the controllers in `UserAvatarRefusalBudgetTest`.
     */
    #[Test]
    #[DataProvider('provideARefusalSpendsTheWriteBudgetBeforeItsRowIsWrittenCases')]
    public function aRefusalSpendsTheWriteBudgetBeforeItsRowIsWritten(
        string $method,
        string $route,
        int $tokensLeft,
        int $status,
        string $type,
    ): void {
        $bucket = $this->bucket($route);
        $left = $bucket->consume()->getRemainingTokens();
        $this->assertGreaterThan(1, $left);
        $this->assertTrue($bucket->consume($left - $tokensLeft)->isAccepted());

        $this->write($method, Uuid::generate());

        $this->assertRefusedAs($status, $type);
        $this->assertSame($tokensLeft, $this->refusalRows(), 'a row for the refusal inside the budget, none over it');

        if (Response::HTTP_TOO_MANY_REQUESTS === $status) {
            $this->assertGreaterThan(0, (int) $this->client->getResponse()->headers->get('Retry-After'));
        }
    }

    /**
     * @return iterable<string, array{string, string, int, int, string}>
     */
    public static function provideARefusalSpendsTheWriteBudgetBeforeItsRowIsWrittenCases(): iterable
    {
        foreach ([['PUT', self::PUT_ROUTE], ['DELETE', self::DELETE_ROUTE]] as [$method, $route]) {
            yield $method . ' with one token left' => [
                $method, $route, 1, Response::HTTP_FORBIDDEN, 'avatar-owner-only',
            ];

            yield $method . ' with the window spent' => [
                $method, $route, 0, Response::HTTP_TOO_MANY_REQUESTS, 'rate-limited',
            ];
        }
    }

    #[Test]
    public function aWriteOnTheCallersOwnAvatarWritesItsOwnRowAndNoRefusal(): void
    {
        $this->connection()->executeStatement(
            'UPDATE identity_user SET avatar_image_id = ? WHERE id = ?',
            [Uuid::generate(), $this->userId],
        );

        $this->write('DELETE', $this->userId);

        $response = $this->client->getResponse();
        $this->assertSame(Response::HTTP_NO_CONTENT, $response->getStatusCode(), (string) $response->getContent());
        $this->assertSame(0, $this->refusalRows());
        $this->assertSame(
            ['USER_AVATAR_REMOVED'],
            OwnerConnection::beside($this->outside)->fetchFirstColumn(
                'SELECT action FROM audit_log WHERE resource_type = ? AND resource_id = ?',
                [FulfilIdentityErasure::AVATAR_RESOURCE_TYPE, $this->userId],
            ),
        );
    }

    private function write(string $method, string $target): void
    {
        $png = (string) \file_get_contents(\dirname(__DIR__, 3) . '/Fixtures/Images/valid.png');
        $this->assertNotSame('', $png, 'the fixture exists, so a PUT that read it would store an image');

        $this->client->request(
            $method,
            '/api/v1/backoffice/users/' . $target . '/avatar',
            server: 'PUT' === $method
                ? ['CONTENT_TYPE' => 'image/png', 'CONTENT_LENGTH' => (string) \strlen($png)]
                : [],
            content: 'PUT' === $method ? $png : null,
        );
    }

    private function assertRefusedAs(int $status, string $type): void
    {
        $response = $this->client->getResponse();
        $this->assertSame($status, $response->getStatusCode(), (string) $response->getContent());
        $this->assertSame($type, Dig::string(\json_decode((string) $response->getContent(), true), 'type'));
    }

    private function refusalRows(): int
    {
        return $this->scalar("SELECT COUNT(*) FROM audit_log WHERE action = '" . self::ACTION . "'");
    }

    private function scalar(string $sql): int
    {
        $count = OwnerConnection::beside($this->outside)->fetchOne($sql);

        return \is_numeric($count) ? (int) $count : -1;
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
     * Removes what a case committed and empties the caller's write bucket on both routes, under the key the throttle
     * derives.
     */
    private function clear(): void
    {
        OwnerConnection::beside($this->outside)->delete('audit_log', ['action' => self::ACTION]);
        OwnerConnection::beside($this->outside)->delete('audit_log', ['resource_id' => $this->userId]);
        $this->outside->executeStatement(
            'UPDATE identity_user SET avatar_image_id = NULL WHERE id = ?',
            [$this->userId],
        );

        foreach ([self::PUT_ROUTE, self::DELETE_ROUTE] as $route) {
            $this->bucket($route)->reset();
        }
    }

    /**
     * The caller's write bucket on one route, under the key the throttle derives.
     */
    private function bucket(string $route): LimiterInterface
    {
        $throttle = self::getContainer()->get(ImageRequestThrottle::class);
        $this->assertInstanceOf(ImageRequestThrottle::class, $throttle);
        $secret = (new ReflectionProperty($throttle, 'secret'))->getValue($throttle);
        $this->assertIsString($secret);
        $limiter = self::getContainer()->get('limiter.image_write_per_identity_route');
        $this->assertInstanceOf(RateLimiterFactoryInterface::class, $limiter);

        return $limiter->create(ImageRequestThrottle::keyFor('images.write', $this->userId, $route, $secret));
    }

    private function connection(): Connection
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $this->assertInstanceOf(EntityManagerInterface::class, $entityManager);

        return $entityManager->getConnection();
    }
}
