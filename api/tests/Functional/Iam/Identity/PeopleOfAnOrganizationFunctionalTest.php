<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Iam\Identity;

use Doctrine\DBAL\Connection;
use Erpify\Iam\Identity\Application\FulfilIdentityErasure;
use Erpify\Iam\Identity\Application\OrganizationPeople;
use Erpify\Iam\Identity\Application\Query\SearchUsersQuery;
use Erpify\Iam\Identity\Application\UserSearcher;
use Erpify\Iam\Identity\Domain\Exception\UserNotFound;
use Erpify\Iam\Identity\Domain\Projection\UserRow;
use Erpify\Iam\Identity\Infrastructure\Persistence\Doctrine\DoctrineOrganizationPeople;
use Erpify\Iam\Invitation\Application\ResendInvitation;
use Erpify\Iam\Invitation\Application\RevokeInvitation;
use Erpify\Iam\Invitation\Application\SendInvitation;
use Erpify\Shared\Access\Domain\Role;
use Erpify\Shared\Search\Domain\SearchCriteria;
use Erpify\Tests\Double\Tenancy\FixedTenantContext;
use Erpify\Tests\Functional\ResolvesContainerServices;
use Erpify\Tests\Functional\SeatsAnOrganization;
use Erpify\Tests\Support\Database\OwnerConnection;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Validator\Exception\ValidationFailedException;

/**
 * Whom an organization reaches: its members, and the person it invited and withdrew, who is a member of nothing. The
 * second has to last as long as that identity does, or nobody could list it or erase it any more.
 *
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects") two organizations and every reader of their people
 */
#[CoversClass(DoctrineOrganizationPeople::class)]
#[CoversClass(SendInvitation::class)]
#[CoversClass(RevokeInvitation::class)]
#[CoversClass(ResendInvitation::class)]
final class PeopleOfAnOrganizationFunctionalTest extends KernelTestCase
{
    use ResolvesContainerServices;
    use SeatsAnOrganization;

    private const string ADDRESS = 'withdrawn@erpify.test';

    private const string OURS = FixedTenantContext::ORGANIZATION_ID;

    private const string THEIRS = FixedTenantContext::OTHER_ORGANIZATION_ID;

    private Connection $owner;

    #[Override]
    protected function setUp(): void
    {
        self::bootKernel();
        $this->owner = OwnerConnection::beside($this->service(Connection::class));
        $this->empty();
        $this->seatOrganization(self::THEIRS);
        $this->enterOrganization(self::OURS);
    }

    protected function tearDown(): void
    {
        $this->empty();
        parent::tearDown();
    }

    #[Test]
    public function aPersonItInvitedIsReachedBeforeAndAfterBeingWithdrawnAndByNobodyElse(): void
    {
        $person = $this->invite();
        $this->assertReachedOnlyByUs($person);

        // The same row through a resend, so what it says of the identity is not lost with a new link.
        $this->service(ResendInvitation::class)->resendForInvitedUser($person);
        $this->service(RevokeInvitation::class)->revokeForInvitedUser($person);

        $this->assertSame(['REVOKED'], $this->owner->fetchFirstColumn('SELECT status FROM identity_user'));
        $this->assertSame([], $this->owner->fetchFirstColumn('SELECT user_id FROM membership'));
        $this->assertReachedOnlyByUs($person);
    }

    #[Test]
    public function aWithdrawnPersonIsStillReachedAfterTheirAddressIsRefusedASecondTimeUntilTheyAreErased(): void
    {
        $person = $this->invite();
        $this->service(RevokeInvitation::class)->revokeForInvitedUser($person);

        try {
            $this->invite();
            $this->fail('An address this organization already invited was invited again.');
        } catch (ValidationFailedException) {
            $this->assertReachedOnlyByUs($person);
        }

        $this->service(FulfilIdentityErasure::class)->execute($person);

        $this->assertSame([], $this->register());
        $next = $this->invite();
        $this->assertNotSame($person, $next);
        $this->assertReachedOnlyByUs($next);
    }

    #[Test]
    public function withdrawingAnInvitationToSomebodyAnotherOrganizationHasLeavesThemToIt(): void
    {
        $person = $this->invite();
        $this->enterOrganization(self::THEIRS);
        $this->assertSame($person, $this->invite());
        $this->assertSame([], $this->register());

        $invitationId = $this->owner->fetchOne(
            'SELECT id FROM iam_invitation WHERE organization_id = ? AND NOT provisions_identity',
            [self::THEIRS],
        );
        $this->assertIsString($invitationId);
        $this->service(RevokeInvitation::class)->revoke($invitationId);

        $this->assertSame(['INVITED'], $this->owner->fetchFirstColumn('SELECT status FROM identity_user'));
        $this->assertSame([], $this->register());
        $this->enterOrganization(self::OURS);
        $this->service(RevokeInvitation::class)->revokeForInvitedUser($person);
        // Both have a revoked invitation to a revoked identity now, and only one of them created it.
        $this->assertReachedOnlyByUs($person);
    }

    /** The invitation goes on saying who provisioned the identity, which is reached only while it is withdrawn. */
    #[Test]
    public function whoeverProvisionedAnIdentityReachesItOnlyWhileItIsWithdrawn(): void
    {
        $person = $this->invite();
        $this->service(RevokeInvitation::class)->revokeForInvitedUser($person);
        $this->owner->executeStatement("UPDATE identity_user SET status = 'ACTIVE' WHERE id = ?", [$person]);

        $this->assertSame([], $this->register());
        $this->expectException(UserNotFound::class);
        $this->service(OrganizationPeople::class)->ensureIncludes($person);
    }

    /** @return string the id of whoever has the address now */
    private function invite(): string
    {
        $this->service(SendInvitation::class)->invite(self::ADDRESS, Role::EDITOR);
        $id = $this->owner->fetchOne('SELECT id FROM identity_user WHERE email = ?', [self::ADDRESS]);
        $this->assertIsString($id);

        return $id;
    }

    private function assertReachedOnlyByUs(string $person): void
    {
        $people = $this->service(OrganizationPeople::class);
        $this->enterOrganization(self::OURS);
        $this->assertSame([$person], $this->register());
        $people->ensureIncludes($person);

        $this->enterOrganization(self::THEIRS);
        $this->assertSame([], $this->register());

        try {
            $people->ensureIncludes($person);
            $this->fail('Another organization reached a person it neither has nor withdrew.');
        } catch (UserNotFound) {
            $this->enterOrganization(self::OURS);
        }
    }

    /** @return list<string> whoever the register of the organization in context lists */
    private function register(): array
    {
        $page = $this->service(UserSearcher::class)->search(
            new SearchUsersQuery(new SearchCriteria(limit: 10, sort: 'email')),
        );

        return \array_map(static fn (UserRow $row): string => $row->id, $page->items);
    }

    private function empty(): void
    {
        $this->owner->executeStatement(
            'TRUNCATE iam_invitation, iam_session, membership, organization, identity_user, event_store, audit_log '
            . 'CASCADE',
        );
    }
}
