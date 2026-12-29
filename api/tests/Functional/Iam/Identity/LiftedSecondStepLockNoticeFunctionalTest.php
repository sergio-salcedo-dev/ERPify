<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Iam\Identity;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Erpify\Iam\Identity\Application\NotifySecondStepNotices;
use Erpify\Iam\Identity\Application\SecondStepVerdict;
use Erpify\Iam\Identity\Application\VerifySecondStep;
use Erpify\Iam\Identity\Domain\Entity\OwedAdministratorAlert;
use Erpify\Iam\Identity\Domain\Entity\User;
use Erpify\Iam\Identity\Domain\Enum\AdministratorAlertKind;
use Erpify\Iam\Identity\Domain\HashedPassword;
use Erpify\Iam\Identity\Domain\Repository\OwedAdministratorAlertRepository;
use Erpify\Iam\Identity\Infrastructure\Messenger\Maintenance\DeliverOwedAdministratorAlertsHandler;
use Erpify\Iam\Identity\Infrastructure\Messenger\Maintenance\DeliverOwedAdministratorAlertsMessage;
use Erpify\Iam\Identity\Infrastructure\Messenger\Maintenance\NotifySecondStepNoticesHandler;
use Erpify\Iam\Identity\Infrastructure\Messenger\Maintenance\NotifySecondStepNoticesMessage;
use Erpify\Iam\Identity\Infrastructure\Persistence\Doctrine\DbalSecondStepNoticeDirectory;
use Erpify\Shared\Access\Domain\Role;
use Erpify\Shared\Uuid\Domain\Uuid;
use Erpify\Tests\Functional\ResolvesContainerServices;
use Erpify\Tests\Functional\SeatsAnOrganization;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Mailer\EventListener\MessageLoggerListener;
use Symfony\Component\Mime\Email;

/**
 * A recovery code that lifts an administrator's second-step lock before the maintenance tick does not retire the
 * lock's notices: over the real second step, the real tick handlers and Postgres, the owner is told the lock in the
 * past tense, and the alert the locking refusal owed every other active administrator is delivered from its own row,
 * once. The lock is seated by statement, so the row the locking refusal writes is seated beside it.
 *
 * Each test runs inside a rolled-back transaction and leaves nothing behind, the sealed key included.
 *
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects") the second step, the tick, the factor row and the mail capture
 */
#[CoversClass(NotifySecondStepNoticesHandler::class)]
#[CoversClass(NotifySecondStepNotices::class)]
#[CoversClass(DbalSecondStepNoticeDirectory::class)]
final class LiftedSecondStepLockNoticeFunctionalTest extends KernelTestCase
{
    use ResolvesContainerServices;
    use SeatsAnEnabledSecondFactor;
    use SeatsAnOrganization;

    private const string LIFTED_SUBJECT = 'Two-step verification locked on your ERPify account';

    private const string ALERT_SUBJECT = 'Two-step verification locked on an ERPify administrator account';

    private const string CLEARED_SUBJECT = 'Wrong verification codes were entered on your ERPify account';

    private EntityManagerInterface $entityManager;

    private Connection $connection;

    #[Override]
    protected function setUp(): void
    {
        self::bootKernel();

        $this->entityManager = $this->service(EntityManagerInterface::class);
        $this->connection = $this->entityManager->getConnection();
    }

    public function testALockLiftedBeforeTheTickIsToldToItsOwnerAndAlertedToTheOtherAdministrators(): void
    {
        $this->connection->beginTransaction();

        try {
            [$ownerId, $ownerEmail] = $this->seedAdministrator();
            [, $otherEmail] = $this->seedAdministrator();
            $this->seatEnabledFactor($ownerId);
            $codes = $this->seatRecoveryCodes($ownerId);
            $this->lockSecondStepOf($ownerId);
            $this->service(OwedAdministratorAlertRepository::class)->owe(
                OwedAdministratorAlert::owe(AdministratorAlertKind::SecondStepLock, $ownerId),
            );
            $this->entityManager->clear();

            $verdict = $this->service(VerifySecondStep::class)->verify($ownerId, $codes[0] ?? '');

            $this->assertSame(SecondStepVerdict::Accepted, $verdict);
            $this->assertFalse($this->secondStepIsLocked($ownerId), 'the recovery code lifted the lock');
            $seeded = [$ownerEmail, $otherEmail];
            $this->assertSame([], $this->recipientsOf(self::LIFTED_SUBJECT, $seeded), 'the second step mailed nothing');

            $this->tick();
            $this->tick();

            $this->assertSame([$ownerEmail], $this->recipientsOf(self::LIFTED_SUBJECT, $seeded));
            $this->assertSame(
                [],
                $this->recipientsOf(self::CLEARED_SUBJECT, $seeded),
                'the lifted lock is one mail, standing for the refusals the code cleared',
            );
            $this->assertSame([$otherEmail], $this->recipientsOf(self::ALERT_SUBJECT, $seeded));
            $this->assertNull($this->liftedLockUntoldAt($ownerId), 'the notice discharged the lifted lock');
        } finally {
            $this->connection->rollBack();
            $this->entityManager->clear();
        }
    }

    private function tick(): void
    {
        $this->service(NotifySecondStepNoticesHandler::class)(new NotifySecondStepNoticesMessage());
        $this->entityManager->clear();
        $this->service(DeliverOwedAdministratorAlertsHandler::class)(new DeliverOwedAdministratorAlertsMessage());
        $this->entityManager->clear();
    }

    /**
     * @return array{string, string} the identity's id and address
     */
    private function seedAdministrator(): array
    {
        $id = Uuid::generate();
        $email = \sprintf('lifted-lock-%s@erpify.test', \str_replace('-', '', $id));
        $user = User::register($id, $email, HashedPassword::fromHash('hashed-' . $id));
        $user->pullDomainEvents();

        $this->entityManager->persist($user);
        $this->entityManager->flush();
        $this->entityManager->clear();
        $this->seatMember($id, roleValues: [Role::ADMIN->value]);

        return [$id, $email];
    }

    /**
     * Only the addresses this test seeded: the tick also serves whatever other identity owes a notice.
     *
     * @param list<string> $among
     *
     * @return list<string>
     */
    private function recipientsOf(string $subject, array $among): array
    {
        $logger = self::getContainer()->get('mailer.message_logger_listener');
        $this->assertInstanceOf(MessageLoggerListener::class, $logger);
        $recipients = [];

        foreach ($logger->getEvents()->getMessages() as $message) {
            if ($message instanceof Email && $subject === $message->getSubject()) {
                foreach ($message->getTo() as $address) {
                    if (\in_array($address->getAddress(), $among, true)) {
                        $recipients[] = $address->getAddress();
                    }
                }
            }
        }

        return $recipients;
    }

    private function liftedLockUntoldAt(string $userId): mixed
    {
        return $this->connection->fetchOne(
            'SELECT lifted_lock_untold_at FROM identity_totp_factor WHERE user_id = CAST(:id AS uuid)',
            ['id' => $userId],
        );
    }
}
