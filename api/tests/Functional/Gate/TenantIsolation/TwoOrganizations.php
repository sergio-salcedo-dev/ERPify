<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Gate\TenantIsolation;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Erpify\Backoffice\Bank\Domain\Entity\Bank;
use Erpify\Backoffice\BankAccount\Domain\BankAccountDetails;
use Erpify\Backoffice\BankAccount\Domain\Entity\BankAccount;
use Erpify\Backoffice\BankAccount\Domain\Entity\BankAccountEvidence;
use Erpify\Backoffice\BankAccount\Domain\Enum\BankAccountStatus;
use Erpify\Backoffice\BankAccount\Domain\Enum\EvidenceKind;
use Erpify\Iam\Identity\Application\TotpSecretVault;
use Erpify\Iam\Identity\Domain\Entity\TotpFactor;
use Erpify\Iam\Invitation\Domain\Entity\Invitation;
use Erpify\Iam\Session\Domain\Entity\Session;
use Erpify\Organization\Membership\Domain\Entity\Membership;
use Erpify\Organization\Organization\Domain\Entity\Organization;
use Erpify\Shared\Access\Domain\Role;
use Erpify\Shared\Audit\Application\AuditLogEntry;
use Erpify\Shared\Audit\Application\AuditLogWriter;
use Erpify\Shared\Audit\Domain\ActorContext;
use Erpify\Shared\Audit\Domain\AuditLevel;
use Erpify\Shared\Audit\Domain\AuditProvenance;
use Erpify\Shared\Audit\Domain\AuditResource;
use Erpify\Shared\Clock\Domain\SystemClock;
use Erpify\Shared\Event\Application\EventStore;
use Erpify\Shared\Event\Application\ProjectionRunner;
use Erpify\Shared\Images\Application\UploadImage;
use Erpify\Shared\Kernel\Domain\Aggregate\AggregateRoot;
use Erpify\Shared\Persistence\Application\TransactionManager;
use Erpify\Shared\Tenancy\Infrastructure\ScopedTenantContext;
use Erpify\Shared\Token\Domain\SingleUseToken;
use Erpify\Shared\Uuid\Domain\Uuid;
use Erpify\Tests\DataFixtures\UserFixtureFactory;
use Psr\Container\ContainerInterface;
use RuntimeException;

/**
 * Seeds two organizations, each with an administrator and a row of every aggregate a tenant owns, through the
 * domain factories and the application's own ports.
 *
 * The database is emptied before a seed as well as after a test, because the suite shares one with no rollback
 * and the walks assert what a whole listing holds.
 *
 * @internal
 *
 * @SuppressWarnings("PHPMD.ExcessiveClassLength") a row of every tenant-owned aggregate
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects") one class knows how a row of every tenant-owned aggregate is
 * made, which is what lets a probe name one by its resource alone
 */
final readonly class TwoOrganizations
{
    public const string PASSWORD = 'isolation-password';

    public const string ELSEWHERE = 'elsewhereMembership';

    /** Who belongs to both, with every role in the first and to read in the second. */
    public const string PERSON = 'person';

    private SeededDocuments $documents;

    public function __construct(private ContainerInterface $container, private TenantRows $rows)
    {
        $this->documents = new SeededDocuments($container);
    }

    /**
     * @return array{SeededOrganization, SeededOrganization}
     */
    public function seed(): array
    {
        $this->rows->empty();
        // A different number of banks each, so that a count of the other one's is not taken for the caller's.
        $organizations = [$this->organization('First', 2), $this->organization('Second', 3)];
        $this->service(ProjectionRunner::class)->catchUpAll();
        $this->service(EntityManagerInterface::class)->clear();

        $unowned = $this->unowned();

        return [
            new SeededOrganization(...[...$organizations[0], 'unowned' => $unowned]),
            new SeededOrganization(...[...$organizations[1], 'unowned' => $unowned]),
        ];
    }

    /**
     * The same two, whose administrator belongs to another organization besides: each to one that is neither.
     *
     * @return array{SeededOrganization, SeededOrganization}
     */
    public function seedWithAnotherOrganizationEach(): array
    {
        [$first, $second] = $this->seed();

        return [$this->withAnother($first), $this->withAnother($second)];
    }

    /**
     * The same two, and one person of both: whatever they may do in the first, they may only read in the second.
     *
     * @return array{SeededOrganization, SeededOrganization}
     */
    public function seedWithOnePersonOfBoth(): array
    {
        [$first, $second] = $this->seed();
        $person = $this->user('person-' . \bin2hex(\random_bytes(6)));

        return [
            $this->joinedBy($person, $first, ...Role::cases()),
            $this->joinedBy($person, $second, Role::VIEWER),
        ];
    }

    /**
     * An entry the installation wrote about none of the organizations, under names either of them can be asked for.
     *
     * @return array<string, string>
     */
    private function unowned(): array
    {
        $values = ['unownedAuditRow' => Uuid::generate(), 'unownedSubject' => Uuid::generate()];
        $this->audit($values['unownedAuditRow'], $values['unownedSubject'], ActorContext::system(), null);

        return $values;
    }

    private function audit(string $id, string $bankId, ActorContext $actor, ?string $correlation): void
    {
        $this->service(AuditLogWriter::class)->write(AuditLogEntry::create(
            'ISOLATION_PROBED',
            AuditLevel::ACTIVITY,
            new AuditProvenance($actor, $correlation, SystemClock::now()),
            AuditResource::of('Bank', $bankId),
            id: $id,
        ));
    }

    /**
     * @return array{id: string, administratorId: string, values: array<string, string>, banks: int}
     */
    private function organization(string $label, int $banks): array
    {
        $id = Uuid::generate();
        // The last hex digits: a v7 id opens with its instant, which two organizations of one test share.
        $token = \strtoupper(\substr($id, -12));
        $this->keep(Organization::provision($id, $label . ' ' . $token));

        $context = $this->service(ScopedTenantContext::class);
        $context->enter($id);

        try {
            $people = $this->people($id, $token);
            $held = $this->banks($id, $token, $banks);
            $uploads = $this->documents->of($people['administrator'], $people['colleague'], $token);
            $auditRow = Uuid::generate();
            $correlation = Uuid::generate();
            $values = [
                'organizationName' => $label . ' ' . $token,
                'token' => $token,
                ...$people,
                ...$held,
                ...$uploads,
                ...$this->accounts($id, $held['bank'], $uploads['evidenceDocument'] ?? '', $token),
                'auditRow' => $auditRow,
                'correlation' => $correlation,
                'otherAuditRow' => $this->auditRowOf($held['emptyBank']),
            ];
            $this->audit(
                $auditRow,
                $held['bank'],
                ActorContext::forUser($people['administrator']),
                $correlation,
            );
        } finally {
            $context->leave();
        }

        return [
            'id' => $id, 'administratorId' => $people['administrator'], 'values' => $values, 'banks' => $banks,
        ];
    }

    /**
     * Two administrators, a member with an avatar and an enabled second factor, somebody invited and somebody whose
     * invitation was withdrawn.
     *
     * @return array{administrator: string, colleague: string, ...<string, string>}
     */
    private function people(string $organizationId, string $token): array
    {
        $image = $this->service(UploadImage::class)->upload(null, $this->picture())->id()->toString();
        $portrait = $this->service(UploadImage::class)->upload(null, $this->picture())->id()->toString();
        $administrator = $this->user('administrator-' . $token, avatar: $portrait);
        $colleague = $this->user('colleague-' . $token);
        $member = $this->user('member-' . $token, avatar: $image);
        $invitee = $this->user('invitee-' . $token, 'INVITED');
        $factorScope = $this->enableSecondFactor($member);

        $invitation = Uuid::generate();
        $memberships = [
            'administratorMembership' => $this->membership($administrator, $organizationId, ...Role::cases()),
            'colleagueMembership' => $this->membership($colleague, $organizationId, ...Role::cases()),
            'memberMembership' => $this->membership($member, $organizationId, Role::VIEWER),
            'inviteeMembership' => $this->membership($invitee, $organizationId, Role::VIEWER),
        ];
        $invited = Invitation::create(
            $invitation,
            $organizationId,
            $invitee,
            SingleUseToken::fromHash(\hash('sha256', $token), SystemClock::now()->modify('+1 day')),
        );
        $invited->markSent();
        $this->keep($invited);
        $this->keep(Session::start(
            Uuid::generate(),
            $administrator,
            $organizationId,
            'Isolation seed',
            null,
            SystemClock::now()->modify('+1 day'),
        ));

        return [
            'administrator' => $administrator,
            'colleague' => $colleague,
            'portrait' => $portrait,
            'factorScope' => $factorScope,
            'member' => $member,
            'memberEmail' => $this->email('member-' . $token),
            'invitee' => $invitee,
            'invitation' => $invitation,
            'withdrawn' => $this->withdrawn($organizationId, $token),
            'avatar' => $image,
            ...$memberships,
        ];
    }

    private function joinedBy(string $person, SeededOrganization $organization, Role ...$roles): SeededOrganization
    {
        $context = $this->service(ScopedTenantContext::class);
        $context->enter($organization->id);

        try {
            $membership = $this->membership($person, $organization->id, ...$roles);
        } finally {
            $context->leave();
        }

        return $organization->with([self::PERSON => $person, 'personMembership' => $membership]);
    }

    private function withAnother(SeededOrganization $organization): SeededOrganization
    {
        $id = Uuid::generate();
        $this->keep(Organization::provision($id, 'Elsewhere ' . $organization->value('token')));
        $context = $this->service(ScopedTenantContext::class);
        $context->enter($id);

        try {
            $membership = $this->membership($organization->administratorId, $id, Role::VIEWER);
        } finally {
            $context->leave();
        }

        return $organization->with(['elsewhere' => $id, self::ELSEWHERE => $membership]);
    }

    /**
     * Somebody whose invitation was withdrawn before they accepted it: a member of nothing.
     */
    private function withdrawn(string $organizationId, string $token): string
    {
        $userId = $this->user('withdrawn-' . $token, 'REVOKED');
        $invitation = Invitation::create(
            Uuid::generate(),
            $organizationId,
            $userId,
            SingleUseToken::fromHash(\hash('sha256', 'withdrawn' . $token), SystemClock::now()->modify('+1 day')),
        );
        $invitation->markSent();
        $invitation->revoke();
        $this->keep($invitation);

        return $userId;
    }

    private function user(string $name, string $status = 'ACTIVE', ?string $avatar = null): string
    {
        $id = Uuid::generate();
        $user = UserFixtureFactory::create($id, $this->email($name), self::PASSWORD, $status);

        if (null !== $avatar) {
            $user->changeAvatar($avatar);
        }

        $this->keep($user);

        return $id;
    }

    private function email(string $name): string
    {
        return \strtolower($name) . '@erpify.test';
    }

    private function membership(string $userId, string $organizationId, Role ...$roles): string
    {
        $id = Uuid::generate();
        $this->keep(Membership::grant($id, $userId, $organizationId, ...$roles));

        return $id;
    }

    private function enableSecondFactor(string $userId): string
    {
        $now = SystemClock::now();
        $scope = Uuid::generate();
        $sealed = $this->service(TotpSecretVault::class)->seal($scope, $userId, 'twenty-bytes-secret!');
        $factor = TotpFactor::enrol(Uuid::generate(), $userId, $scope, $sealed, $now);
        $factor->enable(1, $now);
        $this->keep($factor);

        return $scope;
    }

    /**
     * A bank with a logo, which the accounts belong to, and others with neither.
     *
     * @return array{bank: string, emptyBank: string, ...<string, string>}
     */
    private function banks(string $organizationId, string $token, int $banks): array
    {
        $values = [
            'bank' => Uuid::generate(),
            'bankName' => 'Bank ' . $token,
            'bankShortName' => 'BK' . $token,
            'emptyBank' => Uuid::generate(),
            'emptyBankName' => 'Empty ' . $token,
            'emptyBankShortName' => 'EM' . $token,
            'logo' => $this->service(UploadImage::class)->upload($organizationId, $this->picture())->id()->toString(),
        ];
        $bank = Bank::create($values['bank'], $organizationId, $values['bankName'], $values['bankShortName']);
        $bank->changeLogo($values['logo']);
        $this->keep($bank);
        $this->keep(Bank::create(
            $values['emptyBank'],
            $organizationId,
            $values['emptyBankName'],
            $values['emptyBankShortName'],
        ));

        for ($another = 3; $another <= $banks; ++$another) {
            $name = $another . $token;
            $this->keep(Bank::create(Uuid::generate(), $organizationId, 'Another ' . $name, 'AN' . $name));
        }

        return $values;
    }

    /**
     * An account of the bank with its evidence, and a closed one.
     *
     * @return array<string, string>
     */
    private function accounts(string $organizationId, string $bankId, string $documentId, string $token): array
    {
        $accounts = [
            'bankAccount' => Uuid::generate(),
            'holderName' => 'Holder ' . $token,
            'iban' => TenantRouteRequests::iban(),
            'closedBankAccount' => Uuid::generate(),
            'closedHolderName' => 'Closed ' . $token,
            'closedIban' => TenantRouteRequests::iban(),
            'evidence' => Uuid::generate(),
        ];
        $this->keep(BankAccount::create(
            $accounts['bankAccount'],
            $organizationId,
            $bankId,
            new BankAccountDetails($accounts['holderName'], $accounts['iban']),
        ));
        $closed = BankAccount::create(
            $accounts['closedBankAccount'],
            $organizationId,
            $bankId,
            new BankAccountDetails($accounts['closedHolderName'], $accounts['closedIban']),
        );
        $closed->changeStatus(BankAccountStatus::CLOSED);
        $this->keep($closed);
        $this->keep(BankAccountEvidence::attach(
            $accounts['evidence'],
            $organizationId,
            $accounts['bankAccount'],
            $documentId,
            EvidenceKind::OwnershipCertificate,
        ));

        return $accounts;
    }

    /**
     * The trail writes its own rows as the aggregates are saved, so the harness reads the id it gave one.
     */
    private function auditRowOf(string $resourceId): string
    {
        return $this->text($this->service(Connection::class)->fetchOne(
            'SELECT id FROM audit_log WHERE resource_id = CAST(:id AS uuid) ORDER BY id LIMIT 1',
            ['id' => $resourceId],
        ));
    }

    /**
     * In one transaction, as a use case saves: the audit trail records a change only inside one. The events are
     * appended and not published, so a seed sends no mail and queues nothing.
     */
    private function keep(object $aggregate): void
    {
        $this->service(TransactionManager::class)->transactional(function () use ($aggregate): void {
            $entityManager = $this->service(EntityManagerInterface::class);
            $entityManager->persist($aggregate);
            $entityManager->flush();

            foreach ($aggregate instanceof AggregateRoot ? $aggregate->pullDomainEvents() : [] as $event) {
                $this->service(EventStore::class)->append($event);
            }
        });
    }

    private function picture(): string
    {
        return (string) \file_get_contents(\dirname(__DIR__, 3) . '/Fixtures/Images/valid.png');
    }

    private function text(mixed $value): string
    {
        return \is_string($value) ? $value : throw new RuntimeException('Expected text from the database.');
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $id
     *
     * @return T
     */
    private function service(string $id): object
    {
        $service = $this->container->get($id);

        return $service instanceof $id ? $service : throw new RuntimeException($id . ' is not a service.');
    }
}
