<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Iam\Identity;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Erpify\Iam\Identity\Application\TotpSecretVault;
use Erpify\Iam\Identity\Domain\Entity\TotpFactor;
use Erpify\Iam\Identity\Domain\Repository\TotpFactorRepository;
use Erpify\Iam\Identity\Infrastructure\Security\CrockfordRecoveryCodeAlgorithm;
use Erpify\Iam\Identity\Infrastructure\Security\Rfc6238TotpAlgorithm;
use Erpify\Shared\Clock\Domain\Clock;
use Erpify\Shared\Uuid\Domain\Uuid;
use Erpify\Tests\Support\Database\OwnerConnection;

/**
 * Seats an enabled second factor on an identity through the application's own vault and repository, computes the
 * codes its authenticator would show at the application's clock, and reads back what the second step left on the
 * row. The using class uses {@see \Erpify\Tests\Functional\ResolvesContainerServices}.
 */
trait SeatsAnEnabledSecondFactor
{
    /** Twenty bytes, the length the enrolment draws, so the codes are the ones a real authenticator shows. */
    private const string FACTOR_SECRET = 'twenty-bytes-secret!';

    private function seatEnabledFactor(string $userId): void
    {
        $now = $this->service(Clock::class)->now();
        $scopeId = Uuid::generate();
        $sealed = $this->service(TotpSecretVault::class)->seal($scopeId, $userId, self::FACTOR_SECRET);

        $factor = TotpFactor::enrol(Uuid::generate(), $userId, $scopeId, $sealed, $now);
        $factor->enable($this->currentFactorStep() - 5, $now);

        $this->service(TotpFactorRepository::class)->save($factor);
        $this->service(EntityManagerInterface::class)->clear();
    }

    /**
     * Issues the seated factor's recovery codes the way the application digests them — under the factor's own
     * secret — and answers them in clear, as an activation or a generation would have shown them.
     *
     * @return list<string>
     */
    private function seatRecoveryCodes(string $userId): array
    {
        $issued = (new CrockfordRecoveryCodeAlgorithm())->issue(self::FACTOR_SECRET);

        $this->service(Connection::class)->executeStatement(
            'UPDATE identity_totp_factor SET recovery_code_digests = CAST(:digests AS json) '
            . 'WHERE user_id = CAST(:id AS uuid)',
            ['digests' => \json_encode($issued->digests, JSON_THROW_ON_ERROR), 'id' => $userId],
        );

        return $issued->codes;
    }

    private function lockSecondStepOf(string $userId): void
    {
        $this->service(Connection::class)->executeStatement(
            'UPDATE identity_totp_factor SET failed_code_attempts = :count, second_step_locked_at = now() '
            . 'WHERE user_id = CAST(:id AS uuid)',
            ['count' => TotpFactor::MAX_FAILED_CODES, 'id' => $userId],
        );
    }

    private function recoveryCodesHeldBy(string $userId): int
    {
        $digests = $this->service(Connection::class)->fetchOne(
            'SELECT json_array_length(recovery_code_digests) FROM identity_totp_factor '
            . 'WHERE user_id = CAST(:id AS uuid)',
            ['id' => $userId],
        );
        $this->assertIsNumeric($digests);

        return (int) $digests;
    }

    private function recoveryCodeNoticesOwedTo(string $userId): int
    {
        $owed = $this->service(Connection::class)->fetchOne(
            'SELECT recovery_codes_used_pending_notice FROM identity_totp_factor WHERE user_id = CAST(:id AS uuid)',
            ['id' => $userId],
        );
        $this->assertIsNumeric($owed);

        return (int) $owed;
    }

    private function currentFactorCode(): string
    {
        return (new Rfc6238TotpAlgorithm())->codeAt(self::FACTOR_SECRET, $this->currentFactorStep());
    }

    /**
     * A code no step of the current window matches, so a request carrying it is a wrong code rather than a lucky one.
     */
    private function wrongFactorCode(): string
    {
        $algorithm = new Rfc6238TotpAlgorithm();
        $step = $this->currentFactorStep();
        $window = [
            $algorithm->codeAt(self::FACTOR_SECRET, $step - 1),
            $algorithm->codeAt(self::FACTOR_SECRET, $step),
            $algorithm->codeAt(self::FACTOR_SECRET, $step + 1),
        ];

        return \in_array('000000', $window, true) ? '111111' : '000000';
    }

    private function currentFactorStep(): int
    {
        return \intdiv(
            $this->service(Clock::class)->now()->getTimestamp(),
            Rfc6238TotpAlgorithm::PERIOD_SECONDS,
        );
    }

    private function failedCodeAttemptsOf(string $userId): int
    {
        $count = $this->service(Connection::class)->fetchOne(
            'SELECT failed_code_attempts FROM identity_totp_factor WHERE user_id = CAST(:id AS uuid)',
            ['id' => $userId],
        );
        $this->assertIsNumeric($count);

        return (int) $count;
    }

    private function secondStepIsLocked(string $userId): bool
    {
        $locked = $this->service(Connection::class)->fetchOne(
            'SELECT count(*) FROM identity_totp_factor '
            . 'WHERE user_id = CAST(:id AS uuid) AND second_step_locked_at IS NOT NULL',
            ['id' => $userId],
        );
        $this->assertIsNumeric($locked);

        return 1 === (int) $locked;
    }

    private function auditRowsOf(string $userId, string $action): int
    {
        $count = OwnerConnection::beside($this->service(Connection::class))->fetchOne(
            'SELECT count(*) FROM audit_log WHERE action = :action AND resource_id = CAST(:id AS uuid)',
            ['action' => $action, 'id' => $userId],
        );
        $this->assertIsNumeric($count);

        return (int) $count;
    }

    /**
     * The factor row goes; its key is left live in `dek_keystore` for the reason {@see DrivesTotpEnrolment} gives.
     */
    private function forgetFactorOf(string $userId): void
    {
        $this->service(Connection::class)->executeStatement(
            'DELETE FROM identity_totp_factor WHERE user_id = CAST(:id AS uuid)',
            ['id' => $userId],
        );
    }
}
