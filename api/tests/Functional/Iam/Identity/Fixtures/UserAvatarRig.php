<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Iam\Identity\Fixtures;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Erpify\Iam\Identity\Application\EraseIdentitySubject;
use Erpify\Iam\Identity\Application\UserAvatarHolder;
use Erpify\Iam\Identity\Application\UserFinder;
use Erpify\Iam\Identity\Domain\Repository\OwedAdministratorAlertRepository;
use Erpify\Iam\Identity\Domain\Repository\PasswordResetTokenRepository;
use Erpify\Iam\Identity\Domain\Repository\RecoverySecretRepository;
use Erpify\Iam\Identity\Domain\Repository\TotpFactorRepository;
use Erpify\Iam\Identity\Domain\Repository\UserRepository;
use Erpify\Shared\Audit\Application\AuditLogger;
use Erpify\Shared\Crypto\Application\Keystore;
use Erpify\Shared\Images\Application\ImageAttachment;
use Erpify\Shared\Images\Application\UploadImage;
use Erpify\Shared\Images\Domain\Repository\ImageRepository;
use Erpify\Shared\Images\Infrastructure\InterventionImageProcessor;
use Erpify\Shared\Images\Infrastructure\Persistence\Doctrine\DoctrineImageRepository;
use Erpify\Shared\Persistence\Application\TransactionManager;
use Erpify\Shared\Uuid\Domain\Uuid;
use Erpify\Tests\Functional\Shared\Images\Fixtures\ImageReleaseRig;
use Erpify\Tests\Support\Database\OwnerConnection;
use Erpify\Tests\Unit\Shared\Images\Infrastructure\LocalImageStorages;
use Psr\Log\NullLogger;

/**
 * What the avatar functional cases share: the real services, a SECOND connection that sees only what committed, a
 * storage root of their own, the queue the release requests land in, and the removal of every row and object a case
 * made. Every case commits, so `tearDownRig()` is the only cleanup.
 *
 * @internal
 */
trait UserAvatarRig
{
    private EntityManagerInterface $entityManager;

    private Connection $outside;

    private string $root;

    /** @var list<string> */
    private array $imageIdsBefore = [];

    /** @var list<string> */
    private array $userIds = [];

    private function bootRig(): void
    {
        self::bootKernel();
        $this->entityManager = $this->service(EntityManagerInterface::class);
        // A second connection: only COMMITTED rows are visible from it.
        $this->outside = OwnerConnection::openBeside($this->entityManager->getConnection());
        $this->root = \sys_get_temp_dir() . '/erpify-user-avatar-' . \bin2hex(\random_bytes(6));
        \mkdir($this->root, 0o755, true);

        ImageReleaseRig::purge($this->outside);
        $this->imageIdsBefore = $this->imageIds();
    }

    private function tearDownRig(): void
    {
        if (isset($this->entityManager)) {
            $connection = $this->entityManager->getConnection();

            for ($level = $connection->getTransactionNestingLevel(); $level > 0; --$level) {
                $connection->rollBack();
            }
        }

        if (isset($this->outside)) {
            ImageReleaseRig::purge($this->outside);

            foreach ($this->userIds as $userId) {
                $this->outside->executeStatement('DELETE FROM audit_log WHERE resource_id = ?', [$userId]);
                $this->outside->executeStatement('DELETE FROM identity_user WHERE id = ?', [$userId]);
            }

            foreach (\array_diff($this->imageIds(), $this->imageIdsBefore) as $created) {
                $this->outside->executeStatement('DELETE FROM image WHERE id = ?', [$created]);
            }

            $this->outside->close();
        }

        if (isset($this->root)) {
            \exec('rm -rf ' . \escapeshellarg($this->root));
        }
    }

    private function seedUser(?string $avatarImageId): string
    {
        $id = Uuid::generate();
        $this->outside->executeStatement(
            'INSERT INTO identity_user (id, email, password_hash, roles, status, failed_attempts, created_at, '
            . 'updated_at, avatar_image_id) VALUES (?, ?, ?, ?, ?, 0, NOW(), NOW(), ?)',
            [$id, 'avatar-' . $id . '@erpify.test', 'x', '[]', 'ACTIVE', $avatarImageId],
        );
        $this->userIds[] = $id;

        return $id;
    }

    private function holder(?AuditLogger $auditLogger = null): UserAvatarHolder
    {
        return new UserAvatarHolder(
            $this->service(UserRepository::class),
            $this->service(UserFinder::class),
            $auditLogger ?? $this->service(AuditLogger::class),
        );
    }

    /**
     * The real erasure collaborators, with the release going through the case's own attachment so the ids it queues
     * land in the probe queue every other assertion here reads.
     */
    private function erasure(): EraseIdentitySubject
    {
        return new EraseIdentitySubject(
            $this->service(UserRepository::class),
            $this->service(PasswordResetTokenRepository::class),
            $this->service(RecoverySecretRepository::class),
            $this->service(TotpFactorRepository::class),
            $this->service(Keystore::class),
            $this->transactions(),
            $this->attachment(),
            $this->service(OwedAdministratorAlertRepository::class),
        );
    }

    private function attachment(?TransactionManager $transactions = null): ImageAttachment
    {
        $transactions ??= $this->transactions();

        return new ImageAttachment(
            new UploadImage(
                $this->processor(),
                LocalImageStorages::rootedAt($this->root),
                $this->service(ImageRepository::class),
                $transactions,
            ),
            $transactions,
            (new ImageReleaseRig($this->entityManager))->eventBus(),
            new NullLogger(),
        );
    }

    private function transactions(): TransactionManager
    {
        return $this->service(TransactionManager::class);
    }

    private function processor(): InterventionImageProcessor
    {
        $container = self::getContainer();
        $integer = static fn (string $name): int => (int) $container->getParameter($name);

        return new InterventionImageProcessor(
            $integer('erpify.images.max_input_bytes'),
            $integer('erpify.images.max_decoded_pixels'),
            $integer('erpify.images.max_input_dimension'),
            $integer('erpify.images.max_output_dimension'),
            $integer('erpify.images.encoding_quality'),
            new NullLogger(),
        );
    }

    private function png(): string
    {
        return (string) \file_get_contents(\dirname(__DIR__, 4) . '/Fixtures/Images/valid.png');
    }

    private function heldBy(string $userId): ?string
    {
        $held = $this->outside->fetchOne('SELECT avatar_image_id FROM identity_user WHERE id = ?', [$userId]);

        return \is_string($held) ? $held : null;
    }

    private function userRows(string $userId): int
    {
        $count = $this->outside->fetchOne('SELECT COUNT(*) FROM identity_user WHERE id = ?', [$userId]);

        return \is_numeric($count) ? (int) $count : -1;
    }

    /**
     * @return list<string> the actions of the `UserAvatar` audit rows that committed for this user, oldest first
     */
    private function avatarAuditActions(string $userId): array
    {
        $actions = $this->outside->fetchFirstColumn(
            'SELECT action FROM audit_log WHERE resource_type = ? AND resource_id = ? ORDER BY occurred_on, id',
            ['UserAvatar', $userId],
        );

        return \array_values(\array_filter($actions, \is_string(...)));
    }

    private function queuedFor(string $imageId): int
    {
        return ImageReleaseRig::queuedFor($this->outside, $imageId);
    }

    private function queuedTotal(): int
    {
        $count = $this->outside->fetchOne(
            'SELECT COUNT(*) FROM messenger_messages WHERE queue_name = ?',
            [ImageReleaseRig::QUEUE],
        );

        return \is_numeric($count) ? (int) $count : -1;
    }

    /**
     * @return list<string> the images this case stored
     */
    private function mintedImageIds(): array
    {
        return \array_values(\array_diff($this->imageIds(), $this->imageIdsBefore));
    }

    /**
     * @return list<string>
     */
    private function imageIds(): array
    {
        $ids = [];

        foreach ($this->outside->fetchFirstColumn('SELECT id FROM image') as $id) {
            if (\is_string($id)) {
                $ids[] = $id;
            }
        }

        return $ids;
    }
}
