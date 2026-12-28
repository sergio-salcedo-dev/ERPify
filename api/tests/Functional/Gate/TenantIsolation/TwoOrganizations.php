<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Gate\TenantIsolation;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Erpify\Backoffice\Bank\Domain\Entity\Bank;
use Erpify\Backoffice\BankAccount\Domain\Entity\BankAccount;
use Erpify\Backoffice\BankAccount\Domain\Entity\BankAccountEvidence;
use Erpify\Backoffice\BankAccount\Domain\Enum\BankAccountStatus;
use Erpify\Backoffice\BankAccount\Domain\Enum\EvidenceKind;
use Erpify\Documents\Document\Application\ReceiveDocument;
use Erpify\Documents\Document\Application\Upload\CommitUpload;
use Erpify\Documents\Document\Application\Upload\IdempotencyKeyHasher;
use Erpify\Documents\Document\Application\Upload\UploadEvidence;
use Erpify\Documents\Document\Domain\DocumentState;
use Erpify\Documents\Document\Domain\Entity\UploadIntent;
use Erpify\Documents\Document\Domain\IntakeMetadata;
use Erpify\Documents\Document\Domain\Repository\DocumentRepository;
use Erpify\Documents\Document\Domain\Repository\UploadIntentRepository;
use Erpify\Documents\Document\Domain\Storage\DocumentStorage;
use Erpify\Documents\Document\Domain\Storage\StorageArea;
use Erpify\Documents\Document\Domain\Upload\LegalBasis;
use Erpify\Documents\Document\Domain\Upload\RetentionReason;
use Erpify\Iam\Identity\Application\TotpSecretVault;
use Erpify\Iam\Identity\Domain\Entity\TotpFactor;
use Erpify\Iam\Invitation\Domain\Entity\Invitation;
use Erpify\Organization\Membership\Domain\Entity\Membership;
use Erpify\Organization\Organization\Domain\Entity\Organization;
use Erpify\Shared\Access\Domain\Role;
use Erpify\Shared\Clock\Domain\SystemClock;
use Erpify\Shared\Crypto\Application\EnvelopeEncryptor;
use Erpify\Shared\Crypto\Application\StreamEnvelopeEncryptor;
use Erpify\Shared\Crypto\Domain\EncryptionScopeId;
use Erpify\Shared\Event\Application\EventStore;
use Erpify\Shared\Event\Application\ProjectionRunner;
use Erpify\Shared\Images\Application\UploadImage;
use Erpify\Shared\Images\Domain\ImageId;
use Erpify\Shared\Images\Domain\Storage\ImageStorage;
use Erpify\Shared\Kernel\Domain\Aggregate\AggregateRoot;
use Erpify\Shared\Persistence\Application\TransactionManager;
use Erpify\Shared\Tenancy\Infrastructure\ScopedTenantContext;
use Erpify\Shared\Token\Domain\SingleUseToken;
use Erpify\Shared\Uuid\Domain\Uuid;
use Erpify\Tests\DataFixtures\UserFixtureFactory;
use Erpify\Tests\Support\TenancyRegistry;
use Psr\Container\ContainerInterface;
use RuntimeException;
use Symfony\Component\Uid\Uuid as RandomUuid;

/**
 * Seeds two organizations, each with an administrator and a row of every aggregate a tenant owns, through the
 * domain factories and the application's own ports. SQL writes only what no factory can: the state a document
 * reaches through the scanner.
 *
 * The database is emptied before a seed as well as after a test, because the suite shares one with no rollback
 * and the walks assert what a whole listing holds.
 *
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects") one class knows how a row of every tenant-owned aggregate is
 * made, which is what lets a probe name one by its resource alone
 */
final readonly class TwoOrganizations
{
    public const string PASSWORD = 'isolation-password';

    private const string PDF = "%PDF-1.7\n";

    /** Tables of these verdicts hold rows of an organization or of a person; the rest belong to the installation. */
    private const array ROWS_OF_SOMEBODY = ['tenant-owned', 'identity', 'shared-log'];

    public function __construct(private ContainerInterface $container)
    {
    }

    /**
     * @return array{SeededOrganization, SeededOrganization}
     */
    public function seed(): array
    {
        $this->forget();
        $organizations = [$this->organization('First'), $this->organization('Second')];
        $this->service(ProjectionRunner::class)->catchUpAll();
        $this->service(EntityManagerInterface::class)->clear();

        return $organizations;
    }

    /**
     * Every row of the tables a seed or a probe writes, and the bytes behind them.
     */
    public function forget(): void
    {
        $connection = $this->service(Connection::class);

        foreach ($connection->fetchFirstColumn('SELECT id FROM image') as $id) {
            $this->service(ImageStorage::class)->delete(ImageId::fromString($this->text($id)));
        }

        $scopes = 'SELECT scope_id FROM document UNION SELECT scope_id FROM upload_intent';

        foreach ($connection->fetchFirstColumn($scopes) as $scope) {
            foreach (StorageArea::cases() as $area) {
                $this->service(DocumentStorage::class)->delete($area, $this->text($scope));
            }
        }

        $connection->executeStatement(\sprintf(
            'TRUNCATE %s CASCADE',
            \implode(', ', ['organization', ...self::tables()]),
        ));
    }

    /**
     * Every row that carries a value of the organization, in every table that holds rows of somebody.
     *
     * @return list<string> `<table> <row as JSON>`
     */
    public function rowsOf(SeededOrganization $organization): array
    {
        $rows = \array_map(
            static fn (string $table): string => \sprintf(
                "SELECT '%1\$s ' || to_jsonb(held)::text AS held FROM %1\$s held WHERE to_jsonb(held)::text ~* :any",
                $table,
            ),
            ['organization', ...self::tables()],
        );
        $any = \implode('|', \array_map(\preg_quote(...), $organization->sentinels()));
        $found = $this->service(Connection::class)->fetchFirstColumn(
            \implode(' UNION ALL ', $rows) . ' ORDER BY held',
            ['any' => $any],
        );

        return \array_map($this->text(...), $found);
    }

    /**
     * @return list<string>
     */
    private static function tables(): array
    {
        $tables = [];

        foreach (TenancyRegistry::read(\dirname(__DIR__, 4) . '/.tenancy-table-policy') as $table => $declaration) {
            if (\in_array($declaration->verdict, self::ROWS_OF_SOMEBODY, true)) {
                $tables[] = $table;
            }
        }

        return $tables;
    }

    private function organization(string $label): SeededOrganization
    {
        $id = Uuid::generate();
        // The last hex digits: a v7 id opens with its instant, which two organizations of one test share.
        $token = \strtoupper(\substr($id, -12));
        $this->keep(Organization::provision($id, $label . ' ' . $token));

        $context = $this->service(ScopedTenantContext::class);
        $context->enter($id);

        try {
            $people = $this->people($id, $token);
            $banks = $this->banks($token);
            $uploads = $this->uploads($people['administrator'], $token);
            $values = [
                'organizationName' => $label . ' ' . $token,
                'token' => $token,
                ...$people,
                ...$banks,
                ...$uploads,
                ...$this->accounts($banks['bank'], $uploads['evidenceDocument'], $token),
                'auditRow' => $this->auditRowOf($banks['bank']),
                'otherAuditRow' => $this->auditRowOf($banks['emptyBank']),
            ];
        } finally {
            $context->leave();
        }

        return new SeededOrganization($id, $people['administrator'], $values);
    }

    /**
     * An administrator, a member with an avatar and an enabled second factor, and somebody invited.
     *
     * @return array{administrator: string, ...<string, string>}
     */
    private function people(string $organizationId, string $token): array
    {
        $roles = \array_column(Role::cases(), 'value');
        $image = $this->service(UploadImage::class)->upload($this->picture())->id()->toString();
        $administrator = $this->user('administrator-' . $token, $roles, 'ACTIVE');
        $member = $this->user('member-' . $token, [Role::VIEWER->value], 'ACTIVE', $image);
        $invitee = $this->user('invitee-' . $token, [Role::VIEWER->value], 'INVITED');
        $this->enableSecondFactor($member);

        $invitation = Uuid::generate();
        $memberships = [
            'administratorMembership' => $this->membership($administrator, $organizationId),
            'memberMembership' => $this->membership($member, $organizationId),
            'inviteeMembership' => $this->membership($invitee, $organizationId),
        ];
        $invited = Invitation::create(
            $invitation,
            $organizationId,
            $invitee,
            SingleUseToken::fromHash(\hash('sha256', $token), SystemClock::now()->modify('+1 day')),
        );
        $invited->markSent();
        $this->keep($invited);

        return [
            'administrator' => $administrator,
            'member' => $member,
            'memberEmail' => $this->email('member-' . $token),
            'invitee' => $invitee,
            'invitation' => $invitation,
            'image' => $image,
            ...$memberships,
        ];
    }

    /**
     * @param list<string> $roles
     */
    private function user(string $name, array $roles, string $status, ?string $avatar = null): string
    {
        $id = Uuid::generate();
        $user = UserFixtureFactory::create($id, $this->email($name), self::PASSWORD, $roles, $status);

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

    private function membership(string $userId, string $organizationId): string
    {
        $id = Uuid::generate();
        $this->keep(Membership::grant($id, $userId, $organizationId));

        return $id;
    }

    private function enableSecondFactor(string $userId): void
    {
        $now = SystemClock::now();
        $scope = Uuid::generate();
        $sealed = $this->service(TotpSecretVault::class)->seal($scope, $userId, 'twenty-bytes-secret!');
        $factor = TotpFactor::enrol(Uuid::generate(), $userId, $scope, $sealed, $now);
        $factor->enable(1, $now);
        $this->keep($factor);
    }

    /**
     * A bank with a logo, which the accounts belong to, and one with neither.
     *
     * @return array{bank: string, emptyBank: string, ...<string, string>}
     */
    private function banks(string $token): array
    {
        $values = [
            'bank' => Uuid::generate(),
            'bankName' => 'Bank ' . $token,
            'bankShortName' => 'BK' . $token,
            'emptyBank' => Uuid::generate(),
            'emptyBankName' => 'Empty ' . $token,
            'emptyBankShortName' => 'EM' . $token,
            'logo' => $this->service(UploadImage::class)->upload($this->picture())->id()->toString(),
        ];
        $bank = Bank::create($values['bank'], $values['bankName'], $values['bankShortName']);
        $bank->changeLogo($values['logo']);
        $this->keep($bank);
        $this->keep(Bank::create($values['emptyBank'], $values['emptyBankName'], $values['emptyBankShortName']));

        return $values;
    }

    /**
     * An account of the bank with its evidence, and a closed one.
     *
     * @return array<string, string>
     */
    private function accounts(string $bankId, string $documentId, string $token): array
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
            $bankId,
            $accounts['holderName'],
            $accounts['iban'],
        ));
        $closed = BankAccount::create(
            $accounts['closedBankAccount'],
            $bankId,
            $accounts['closedHolderName'],
            $accounts['closedIban'],
        );
        $closed->changeStatus(BankAccountStatus::CLOSED);
        $this->keep($closed);
        $this->keep(BankAccountEvidence::attach(
            $accounts['evidence'],
            $accounts['bankAccount'],
            $documentId,
            EvidenceKind::OwnershipCertificate,
        ));

        return $accounts;
    }

    /**
     * A document ready to be read, one kept as evidence, one whose scan failed, and an upload nobody has sent yet.
     *
     * @return array{evidenceDocument: string, ...<string, string>}
     */
    private function uploads(string $actorId, string $token): array
    {
        $values = [
            'document' => $this->document($actorId, 'contract-' . $token, DocumentState::Ready),
            'evidenceDocument' => $this->document($actorId, 'evidence-' . $token, DocumentState::Ready),
            'failedDocument' => $this->document($actorId, 'failed-' . $token, DocumentState::ScanFailed),
            'filename' => 'contract-' . $token,
            'upload' => Uuid::generate(),
            'idempotencyKey' => 'key-' . $token,
        ];
        $scope = RandomUuid::v4()->toRfc4122();
        $intents = $this->service(UploadIntentRepository::class);
        $intents->insertUnlessKeyTaken(UploadIntent::declare(
            $values['upload'],
            $actorId,
            $scope,
            \strlen(TenantRouteRequests::UPLOADED),
            \hash('sha256', TenantRouteRequests::UPLOADED),
            $this->service(IdempotencyKeyHasher::class)->hash($actorId, $values['idempotencyKey']),
            RetentionReason::ContractExecution,
            LegalBasis::LegitimateInterests,
            null,
            $intents->now(),
        ));

        // The series of a first version carries the id of that version.
        return [...$values, 'series' => $values['document']];
    }

    private function document(string $uploaderId, string $filename, DocumentState $state): string
    {
        $scope = RandomUuid::v4()->toRfc4122();
        $encryptionScope = EncryptionScopeId::forDocument($scope);
        $plaintext = self::PDF . $filename;
        $storage = $this->service(DocumentStorage::class);
        $sealer = $this->service(StreamEnvelopeEncryptor::class);

        $source = \fopen('php://memory', 'w+') ?: throw new RuntimeException('No memory stream.');
        \fwrite($source, $plaintext);
        \rewind($source);
        $storage->stageWith($scope, static function ($sink) use ($sealer, $encryptionScope, $source): void {
            $sealer->seal($encryptionScope, $source, $sink, UploadEvidence::ORIGINAL_ASSOCIATED_DATA);
        });
        \fclose($source);

        $id = $this->service(ReceiveDocument::class)->receive(
            $scope,
            $uploaderId,
            \hash('sha256', $plaintext),
            \strlen($plaintext),
            intake: new IntakeMetadata(
                $this->service(EnvelopeEncryptor::class)->encrypt(
                    $encryptionScope,
                    $filename . '.pdf',
                    CommitUpload::filenameAssociatedData($scope),
                ),
                EvidenceKind::OwnershipCertificate->retentionReason(),
                EvidenceKind::OwnershipCertificate->legalBasis(),
            ),
        )->documentId();
        $storage->promote($scope);
        $this->service(DocumentRepository::class)->markPromoted($id);
        $this->service(Connection::class)->executeStatement(
            'UPDATE document SET state = :state WHERE id = CAST(:id AS uuid)',
            ['state' => $state->value, 'id' => $id],
        );

        return $id;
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
