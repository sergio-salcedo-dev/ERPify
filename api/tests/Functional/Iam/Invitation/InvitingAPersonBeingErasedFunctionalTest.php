<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Iam\Invitation;

use Doctrine\DBAL\Connection;
use Erpify\Iam\Identity\Application\EraseSubjectInvitations;
use Erpify\Iam\Identity\Application\FulfilIdentityErasure;
use Erpify\Iam\Identity\Domain\Repository\UserRepository;
use Erpify\Iam\Invitation\Application\SendInvitation;
use Erpify\Shared\Access\Domain\Role;
use Erpify\Shared\Persistence\Application\TransactionManager;
use Erpify\Shared\Uuid\Domain\Uuid;
use Erpify\Tests\DataFixtures\UserFixtureFactory;
use Erpify\Tests\Double\Tenancy\FixedTenantContext;
use Erpify\Tests\Functional\Iam\RunsARivalProcess;
use Erpify\Tests\Functional\ResolvesContainerServices;
use Erpify\Tests\Functional\SeatsAnOrganization;
use Erpify\Tests\Support\Database\OwnerConnection;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Process\Process;

/**
 * One organization invites a person while another erases them. The two take turns on the address, so the erasure ends
 * every pending invitation there was that is its to end, and one sent after it is for an address nobody has.
 *
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects") two use cases of two contexts, in two processes
 */
#[CoversClass(SendInvitation::class)]
#[CoversClass(EraseSubjectInvitations::class)]
final class InvitingAPersonBeingErasedFunctionalTest extends KernelTestCase
{
    use ResolvesContainerServices;
    use RunsARivalProcess;
    use SeatsAnOrganization;

    private const string ADDRESS = 'being-erased@erpify.test';

    private Connection $connection;

    private Connection $owner;

    private string $person;

    #[Override]
    protected function setUp(): void
    {
        self::bootKernel();
        $this->connection = $this->service(Connection::class);
        $this->owner = OwnerConnection::beside($this->connection);
        $this->empty();
        $this->seatOrganization(FixedTenantContext::OTHER_ORGANIZATION_ID);
        $this->enterOrganization();
        $this->person = $this->account(self::ADDRESS);
    }

    protected function tearDown(): void
    {
        $this->empty();
        parent::tearDown();
    }

    #[Test]
    public function anInvitationThatWaitedForTheErasureIsForAnAddressNobodyHas(): void
    {
        $this->seatMember($this->person);

        $rival = $this->service(TransactionManager::class)->transactional(function (): Process {
            $this->service(FulfilIdentityErasure::class)->execute($this->person);
            $rival = $this->rival('invite', FixedTenantContext::OTHER_ORGANIZATION_ID, self::ADDRESS);
            $this->untilItWaitsFor($this->connection, $rival);

            return $rival;
        });

        $this->assertSame('done', $this->outcomeOf($rival));
        $this->assertSame([self::ADDRESS], $this->invited());
        $this->assertSame([], $this->owner->fetchFirstColumn('SELECT id FROM identity_user'));
        $this->assertNotSame($this->person, $this->owner->fetchOne('SELECT invited_user_id FROM iam_invitation'));
    }

    /**
     * The operator ends them all. An organization ends its own, and is not told that another has one.
     *
     * @param list<string> $left
     */
    #[Test]
    #[DataProvider('provideAnErasureThatWaitedForAnInvitationEndsItWhenItIsItsToEndCases')]
    public function anErasureThatWaitedForAnInvitationEndsItWhenItIsItsToEnd(bool $asAnAdministrator, array $left): void
    {
        $this->seatMember($this->person, FixedTenantContext::OTHER_ORGANIZATION_ID);
        $administrator = $this->account('administrator@erpify.test');
        $this->seatMember($administrator, FixedTenantContext::OTHER_ORGANIZATION_ID, [Role::ADMIN->value]);

        $rival = $this->service(TransactionManager::class)->transactional(
            function () use ($asAnAdministrator, $administrator): Process {
                $this->service(SendInvitation::class)->invite(self::ADDRESS, Role::EDITOR);
                $rival = $this->rival(
                    'erase',
                    $asAnAdministrator ? FixedTenantContext::OTHER_ORGANIZATION_ID : null,
                    $this->person,
                    $asAnAdministrator ? $administrator : null,
                );
                $this->untilItWaitsFor($this->connection, $rival);

                return $rival;
            },
        );

        $this->assertSame('done', $this->outcomeOf($rival));
        $this->assertSame([$administrator], $this->owner->fetchFirstColumn('SELECT id FROM identity_user'));
        $this->assertSame($left, $this->invited());
    }

    /**
     * @return iterable<string, array{bool, list<string>}>
     */
    public static function provideAnErasureThatWaitedForAnInvitationEndsItWhenItIsItsToEndCases(): iterable
    {
        yield 'by the operator' => [false, []];
        yield 'by an administrator of another organization' => [true, [self::ADDRESS]];
    }

    /**
     * @return list<mixed>
     */
    private function invited(): array
    {
        return $this->owner->fetchFirstColumn('SELECT address FROM iam_invitation');
    }

    private function account(string $address): string
    {
        $id = Uuid::generate();
        $user = UserFixtureFactory::create($id, $address, 'a-password');
        $user->pullDomainEvents();
        $this->service(UserRepository::class)->save($user);

        return $id;
    }

    private function empty(): void
    {
        $this->owner->executeStatement(
            'TRUNCATE iam_invitation, iam_session, membership, organization, identity_user, event_store, audit_log, '
            . 'identity_erasure_resweep CASCADE',
        );
    }
}
