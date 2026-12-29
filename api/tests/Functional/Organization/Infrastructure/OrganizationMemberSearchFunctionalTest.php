<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Organization\Infrastructure;

use Erpify\Organization\Membership\Domain\Entity\Membership;
use Erpify\Organization\Membership\Infrastructure\Controller\OrganizationMemberSearchController;
use Erpify\Organization\Membership\Infrastructure\Persistence\Doctrine\DoctrineOrganizationMemberSearchRepository;
use Erpify\Shared\Access\Domain\Role;
use Erpify\Shared\Uuid\Domain\Uuid;
use JsonException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Response;

/**
 * `GET /organization/members` against real Postgres, with two organizations in the store: which memberships
 * are listed, what a row carries, how the keyset walks them and what its cursor holds.
 *
 * @internal
 *
 * @SuppressWarnings("PHPMD.TooManyPublicMethods")
 */
#[CoversClass(OrganizationMemberSearchController::class)]
#[CoversClass(DoctrineOrganizationMemberSearchRepository::class)]
final class OrganizationMemberSearchFunctionalTest extends WebTestCase
{
    use DrivesTheOrganizationReadSurface;

    private const string MEMBERS = '/api/v1/organization/members';

    /** The members seeded into the caller's organization, in the order `sort()` gives their emails. */
    private const array OWN_SEEDED = [
        'orgread-own-1@erpify.test',
        'orgread-own-2@erpify.test',
        'orgread-own-3@erpify.test',
        'orgread-own-early@erpify.test',
    ];

    /**
     * Every membership whose identity exists is listed, whatever state that identity is in — an invited,
     * suspended or deactivated member included, as the register shows them — and no member of the other
     * organization appears.
     *
     * @throws JsonException
     */
    public function testTheMembersAreThoseOfTheCallersOrganizationWhateverTheirStatus(): void
    {
        $this->signInAsAdministratorOf(self::OWN_ORGANIZATION_ID);

        $body = $this->get(self::MEMBERS . '?limit=100');

        self::assertResponseIsSuccessful();
        $statuses = \array_column($this->rows($body), 'status', 'email');
        \ksort($statuses);
        $this->assertSame(
            [
                self::FUNCTIONAL_ADMIN_EMAIL => 'ACTIVE',
                'orgread-own-1@erpify.test' => 'SUSPENDED',
                'orgread-own-2@erpify.test' => 'DEACTIVATED',
                'orgread-own-3@erpify.test' => 'ACTIVE',
                'orgread-own-early@erpify.test' => 'INVITED',
            ],
            $statuses,
        );
    }

    /**
     * @throws JsonException
     */
    public function testAMemberRowCarriesTheIdentityDisplayDataAndNothingElse(): void
    {
        $this->signInAsAdministratorOf(self::OWN_ORGANIZATION_ID);

        $rows = \array_column($this->rows($this->get(self::MEMBERS . '?limit=100')), null, 'email');
        $this->assertArrayHasKey('orgread-own-2@erpify.test', $rows);
        $this->assertArrayHasKey('orgread-own-early@erpify.test', $rows);
        $row = $rows['orgread-own-2@erpify.test'];
        $early = $rows['orgread-own-early@erpify.test'];

        $this->assertSame(['userId', 'email', 'status', 'roles', 'joinedAt'], \array_keys($row));
        $this->assertSame([Role::EDITOR->value, Role::VIEWER->value], $this->value($row, 'roles'));
        $this->assertSame($this->userIdOf('orgread-own-2@erpify.test'), $this->value($row, 'userId'));
        $this->assertSame('2031-02-03T04:05:06+00:00', $early['joinedAt'] ?? null);
    }

    /**
     * A membership binding an id no identity backs — an erasure not yet reconciled — lists nobody. The
     * request still succeeds, and the page is one row shorter than the memberships it was cut from.
     *
     * @throws JsonException
     */
    public function testAMembershipWhoseIdentityIsGoneIsNotListed(): void
    {
        $this->signInAsAdministratorOf(self::OWN_ORGANIZATION_ID);
        $orphanUserId = Uuid::generate();
        $this->seatMember($orphanUserId, self::OWN_ORGANIZATION_ID);

        $body = $this->get(self::MEMBERS . '?limit=100&paginationMode=detailed');

        self::assertResponseIsSuccessful();
        $this->assertNotContains($orphanUserId, \array_column($this->rows($body), 'userId'));
        $this->assertCount(5, $this->rows($body));
        // The total counts memberships, the orphan included: it is the page's navigation, not a head count.
        $this->assertSame(6, $this->value($this->object($body, 'pagination'), 'count'));
    }

    /**
     * One row a page, following the server's links verbatim: every member of the organization is visited
     * exactly once in either direction, although four of the five were granted at the same instant and are
     * told apart by the id tie-break alone, and walking `prev` from the last page retraces the same rows.
     *
     * @throws JsonException
     */
    #[DataProvider('provideTheKeysetWalkVisitsEveryMemberOnceCases')]
    public function testTheKeysetWalkVisitsEveryMemberOnce(string $query): void
    {
        $this->signInAsAdministratorOf(self::OWN_ORGANIZATION_ID);

        $forward = [];
        $page = $this->get(self::MEMBERS . $query);

        while (true) {
            self::assertResponseIsSuccessful();
            $forward = [...$forward, ...$this->emails($page)];
            $next = $this->link($page, 'next');

            if (null === $next) {
                break;
            }

            $this->assertStringStartsWith(self::MEMBERS . '?', $next);
            $this->assertLessThan(10, \count($forward), 'The walk does not terminate.');
            $page = $this->get($next);
        }

        $visited = $forward;
        \sort($visited);
        $this->assertSame([self::FUNCTIONAL_ADMIN_EMAIL, ...self::OWN_SEEDED], $visited);

        $backward = $this->emails($page);

        while (null !== ($prev = $this->link($page, 'prev'))) {
            $page = $this->get($prev);
            self::assertResponseIsSuccessful();
            $backward = [...$this->emails($page), ...$backward];
            $this->assertLessThan(10, \count($backward), 'The walk back does not terminate.');
        }

        $this->assertSame($forward, $backward);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideTheKeysetWalkVisitsEveryMemberOnceCases(): iterable
    {
        yield 'default order' => ['?limit=1'];

        yield 'joinedAt ascending' => ['?sort=joinedAt&direction=ASC&limit=1'];

        yield 'joinedAt descending' => ['?sort=joinedAt&direction=DESC&limit=1'];
    }

    /**
     * @throws JsonException
     */
    public function testJoinedAtAscendingPutsTheEarliestMembershipFirst(): void
    {
        $this->signInAsAdministratorOf(self::OWN_ORGANIZATION_ID);

        $emails = $this->emails($this->get(self::MEMBERS . '?sort=joinedAt&direction=ASC&limit=1'));

        $this->assertSame(['orgread-own-early@erpify.test'], $emails);
    }

    /**
     * @throws JsonException
     */
    public function testACursorMintedUnderAnotherLimitOrOnAnotherRouteIsRefused(): void
    {
        $this->signInAsAdministratorOf(self::OWN_ORGANIZATION_ID);

        $next = $this->link($this->get(self::MEMBERS . '?limit=1'), 'next');
        $this->assertIsString($next);

        $otherLimit = $this->get(self::MEMBERS . '?limit=2&after=' . \rawurlencode($this->cursorOf($next)));
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        $this->assertSame('invalid-cursor', $otherLimit['type'] ?? null);

        $usersNext = $this->link($this->get('/api/v1/backoffice/users?limit=1'), 'next');
        $this->assertIsString($usersNext);

        $otherRoute = $this->get(self::MEMBERS . '?limit=1&after=' . \rawurlencode($this->cursorOf($usersNext)));
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        $this->assertSame('invalid-cursor', $otherRoute['type'] ?? null);
    }

    /**
     * @throws JsonException
     */
    #[DataProvider('provideWhatTheRouteDoesNotPublishIsRefusedCases')]
    public function testWhatTheRouteDoesNotPublishIsRefused(string $query, string $type): void
    {
        $this->signInAsAdministratorOf(self::OWN_ORGANIZATION_ID);

        $problem = $this->get(self::MEMBERS . $query);

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        $this->assertSame($type, $problem['type'] ?? null);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function provideWhatTheRouteDoesNotPublishIsRefusedCases(): iterable
    {
        yield 'a filter on the email' => [
            '?filters[0][field]=email&filters[0][operator]=eq&filters[0][value]=orgread-own-1@erpify.test',
            'unknown-search-field',
        ];

        yield 'a filter on the status' => [
            '?filters[0][field]=status&filters[0][operator]=eq&filters[0][value]=ACTIVE',
            'unknown-search-field',
        ];

        yield 'a sort on the email' => ['?sort=email', 'unknown-sort-field'];

        yield 'a sort on the roles' => ['?sort=roles', 'unknown-sort-field'];
    }

    /**
     * A manager belongs to the organization and reads its profile, and is still refused the list: the rows
     * are person data, governed by the permission that governs the users register.
     *
     * @throws JsonException
     */
    public function testAMemberWithoutTheRegisterPermissionIsRefusedTheMembers(): void
    {
        $this->authenticateAs(
            $this->client,
            self::FUNCTIONAL_USER_EMAIL,
            [Role::AUDIT_READER->value, Role::MANAGER->value],
            self::OWN_ORGANIZATION_ID,
        );

        $problem = $this->get(self::MEMBERS);

        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        $this->assertSame('forbidden', $problem['type'] ?? null);
    }
}
