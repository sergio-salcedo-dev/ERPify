<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Iam;

use Closure;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Erpify\Iam\Identity\Application\FulfilIdentityErasure;
use Erpify\Iam\Identity\Application\ReconcileErasedSubjectReferences;
use Erpify\Iam\Identity\Domain\Entity\OwedAdministratorAlert;
use Erpify\Iam\Identity\Domain\Entity\User;
use Erpify\Iam\Identity\Domain\Enum\AdministratorAlertKind;
use Erpify\Iam\Identity\Domain\Repository\OwedAdministratorAlertRepository;
use Erpify\Iam\Identity\Domain\Repository\UserRepository;
use Erpify\Iam\Identity\Infrastructure\Messenger\Maintenance\AlertAdministratorsOfLockoutsHandler;
use Erpify\Iam\Identity\Infrastructure\Messenger\Maintenance\AlertAdministratorsOfLockoutsMessage;
use Erpify\Iam\Identity\Infrastructure\Messenger\Maintenance\DeliverOwedAdministratorAlertsHandler;
use Erpify\Iam\Identity\Infrastructure\Messenger\Maintenance\DeliverOwedAdministratorAlertsMessage;
use Erpify\Iam\Identity\Infrastructure\Messenger\Maintenance\PruneRetiredSessionsHandler;
use Erpify\Iam\Identity\Infrastructure\Messenger\Maintenance\PruneRetiredSessionsMessage;
use Erpify\Iam\Invitation\Domain\Entity\Invitation;
use Erpify\Iam\Session\Domain\Entity\Session;
use Erpify\Organization\Membership\Domain\Entity\Membership;
use Erpify\Shared\Access\Domain\Role;
use Erpify\Shared\Clock\Domain\Clock;
use Erpify\Shared\Tenancy\Infrastructure\ScopedTenantContext;
use Erpify\Shared\Uuid\Domain\Uuid;
use Erpify\Tests\DataFixtures\UserFixtureFactory;
use Erpify\Tests\Double\Tenancy\FixedTenantContext;
use Erpify\Tests\Functional\ResolvesContainerServices;
use Erpify\Tests\Functional\SeatsAnOrganization;
use Erpify\Tests\Support\Database\OwnerConnection;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Mailer\EventListener\MessageLoggerListener;
use Symfony\Component\Mime\Email;

/**
 * A schedule, a command and an erasure work with no organization in context, where a policy answers no rows and no
 * error: a sweep that reached nothing would report success for ever. Each runs here as the container wires it, on the
 * application's own roles, over the rows of two organizations.
 *
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects") one entry point per scenario, and the rows of three contexts
 */
#[CoversClass(PruneRetiredSessionsHandler::class)]
#[CoversClass(ReconcileErasedSubjectReferences::class)]
#[CoversClass(FulfilIdentityErasure::class)]
#[CoversClass(AlertAdministratorsOfLockoutsHandler::class)]
final class WorkWithNobodyInContextFunctionalTest extends KernelTestCase
{
    use ResolvesContainerServices;
    use SeatsAnOrganization;

    private const array ORGANIZATIONS = [
        FixedTenantContext::ORGANIZATION_ID,
        FixedTenantContext::OTHER_ORGANIZATION_ID,
    ];

    private const array NAMING_A_PERSON = [
        'membership' => 'user_id',
        'iam_session' => 'user_id',
        'iam_invitation' => 'invited_user_id',
    ];

    private Connection $owner;

    #[Override]
    protected function setUp(): void
    {
        self::bootKernel();
        $this->owner = OwnerConnection::beside($this->service(Connection::class));
        $this->empty();
        \array_map($this->seatOrganization(...), self::ORGANIZATIONS);
        $this->service(ScopedTenantContext::class)->reset();
    }

    protected function tearDown(): void
    {
        $this->empty();
        parent::tearDown();
    }

    #[Test]
    public function theRetentionSweepDeletesTheSessionsOfEveryOrganization(): void
    {
        $person = Uuid::generate();

        foreach (self::ORGANIZATIONS as $organizationId) {
            $this->plantSession($person, $organizationId, "now() - interval '9 years'");
            $this->plantSession($person, $organizationId, "now() + interval '99 years'");
        }

        $this->service(PruneRetiredSessionsHandler::class)(new PruneRetiredSessionsMessage());

        $this->assertSame(
            self::ORGANIZATIONS,
            $this->owner->fetchFirstColumn('SELECT organization_id FROM iam_session ORDER BY organization_id'),
        );
    }

    #[Test]
    public function theReconcilerNamesAPersonOnlyAnotherOrganizationStillHolds(): void
    {
        $orphans = [];

        foreach (self::ORGANIZATIONS as $organizationId) {
            $orphans[] = $this->plantEverythingOf(Uuid::generate(), $organizationId);
        }

        \sort($orphans);
        $reported = [];

        $verdict = $this->service(ReconcileErasedSubjectReferences::class)->unreconciledReferences();

        foreach ($verdict->findings() as $finding) {
            $reported[$finding->axis->key()] = $finding->subjectIds;
        }

        $axes = [
            Membership::class . '::$userId',
            Session::class . '::$userId',
            Invitation::class . '::$invitedUserId',
        ];

        foreach ($axes as $axis) {
            $this->assertArrayHasKey($axis, $reported);
            $this->assertEqualsCanonicalizing($orphans, $reported[$axis], $axis);
        }
    }

    /** The erasure is of a person, so it reaches what each organization holds of them and leaves everybody else. */
    #[Test]
    public function theErasureDeletesWhatEveryOrganizationHoldsOfThePerson(): void
    {
        $erased = $this->person();
        $kept = $this->person();
        $this->plantEverythingOf($erased, self::ORGANIZATIONS[1]);
        $this->plantSession($erased, self::ORGANIZATIONS[0], 'now()');
        $this->plantInvitation($erased, self::ORGANIZATIONS[0]);
        $this->plantEverythingOf($kept, self::ORGANIZATIONS[1]);

        $this->service(FulfilIdentityErasure::class)->execute($erased);

        foreach (self::NAMING_A_PERSON as $table => $column) {
            $this->assertSame(
                [$kept],
                $this->owner->fetchFirstColumn(\sprintf('SELECT %s FROM %s', $column, $table)),
                $table,
            );
        }
    }

    #[Test]
    public function aLockoutIsToldToTheAdministratorsOfTheLockedPersonsOrganizationAlone(): void
    {
        $now = $this->service(Clock::class)->now();
        $lock = static function (User $user) use ($now): void {
            while (!$user->isLockedAt($now)) {
                $user->recordFailedAttempt($now);
            }
        };
        [$ours, $theirs] = self::ORGANIZATIONS;
        $this->seatMember($this->person('bystander'), $ours, [Role::ADMIN->value]);
        $this->seatMember($this->person('locked', $lock), $theirs, [Role::ADMIN->value]);
        $this->seatMember($this->person('colleague'), $theirs, [Role::ADMIN->value]);

        $this->service(AlertAdministratorsOfLockoutsHandler::class)(new AlertAdministratorsOfLockoutsMessage());
        $this->service(EntityManagerInterface::class)->clear();
        $this->service(DeliverOwedAdministratorAlertsHandler::class)(new DeliverOwedAdministratorAlertsMessage());

        $this->assertSame(['colleague@erpify.test'], $this->mailed());
    }

    #[Test]
    public function anOwedAlertIsDeliveredToTheAdministratorsOfThePersonsOrganizationAlone(): void
    {
        [$ours, $theirs] = self::ORGANIZATIONS;
        $subject = $this->person('reset');
        $this->seatMember($this->person('bystander'), $ours, [Role::ADMIN->value]);
        $this->seatMember($subject, $theirs, [Role::ADMIN->value]);
        $this->seatMember($this->person('colleague'), $theirs, [Role::ADMIN->value]);
        $alerts = $this->service(OwedAdministratorAlertRepository::class);
        $alerts->owe(OwedAdministratorAlert::owe(AdministratorAlertKind::FactorReset, $subject));
        $this->service(EntityManagerInterface::class)->flush();

        $this->service(DeliverOwedAdministratorAlertsHandler::class)(new DeliverOwedAdministratorAlertsMessage());

        $this->assertSame(['colleague@erpify.test'], $this->mailed());
        $this->assertSame([], $alerts->due($this->service(Clock::class)->now(), 1), 'the alert is still owed');
    }

    /**
     * @param (Closure(User): void)|null $shape
     */
    private function person(?string $name = null, ?Closure $shape = null): string
    {
        $id = Uuid::generate();
        $user = UserFixtureFactory::create($id, ($name ?? $id) . '@erpify.test', 'a-password');
        $shape?->__invoke($user);
        $user->pullDomainEvents();
        $this->service(UserRepository::class)->save($user);

        return $id;
    }

    private function plantEverythingOf(string $person, string $organizationId): string
    {
        $this->seatMember($person, $organizationId);
        $this->plantSession($person, $organizationId, 'now()');
        $this->plantInvitation($person, $organizationId);

        return $person;
    }

    private function plantSession(string $person, string $organizationId, string $expiresAt): void
    {
        $this->owner->executeStatement(
            'INSERT INTO iam_session (id, user_id, organization_id, status, device, expires_at, created_at, '
            . "updated_at) VALUES (gen_random_uuid(), ?, ?, 'ACTIVE', 'planted', " . $expiresAt . ', now(), now())',
            [$person, $organizationId],
        );
    }

    private function plantInvitation(string $person, string $organizationId): void
    {
        $this->owner->executeStatement(
            'INSERT INTO iam_invitation (id, invited_user_id, organization_id, token_hash, status, expires_at, '
            . "created_at, updated_at) VALUES (gen_random_uuid(), ?, ?, 'planted', 'ACCEPTED', now(), now(), now())",
            [$person, $organizationId],
        );
    }

    /** @return list<string> */
    private function mailed(): array
    {
        $logger = self::getContainer()->get('mailer.message_logger_listener');
        $this->assertInstanceOf(MessageLoggerListener::class, $logger);
        $recipients = [];

        foreach ($logger->getEvents()->getMessages() as $message) {
            if ($message instanceof Email) {
                $recipients[] = ($message->getTo()[0] ?? null)?->getAddress() ?? '';
            }
        }

        return $recipients;
    }

    private function empty(): void
    {
        $this->owner->executeStatement(
            'TRUNCATE iam_invitation, iam_session, membership, organization, identity_user, event_store, audit_log, '
            . 'identity_owed_administrator_alert CASCADE',
        );
    }
}
