<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Iam\Identity\Application;

use Closure;
use DateTimeImmutable;
use Erpify\Iam\Identity\Application\AlertOtherAdministratorsBestEffort;
use Erpify\Iam\Identity\Application\DisableTotpFactor;
use Erpify\Iam\Identity\Application\ProveCurrentPassword;
use Erpify\Iam\Identity\Application\SendSecondStepNoticeEmailBestEffort;
use Erpify\Iam\Identity\Application\TotpSecretVault;
use Erpify\Iam\Identity\Domain\Entity\TotpFactor;
use Erpify\Iam\Identity\Domain\Entity\User;
use Erpify\Iam\Identity\Domain\HashedPassword;
use Erpify\Iam\Identity\Domain\Repository\AdministratorAddressBook;
use Erpify\Iam\Identity\Infrastructure\Security\CrockfordRecoveryCodeAlgorithm;
use Erpify\Iam\Identity\Infrastructure\Security\Rfc6238TotpAlgorithm;
use Erpify\Shared\Crypto\Application\Keystore;
use Erpify\Shared\Crypto\Domain\EncryptionScopeId;
use Erpify\Tests\Unit\Iam\Identity\Domain\Entity\Mother\TotpFactorMother;
use Erpify\Tests\Unit\Iam\Identity\Domain\Entity\Mother\UserMother;
use Erpify\Tests\Unit\Shared\Audit\Infrastructure\Double\RecordingAuditLogger;
use Erpify\Tests\Unit\Shared\Crypto\InMemoryKeystore;
use Psr\Log\NullLogger;

/**
 * The disable's scene, shared by the classes that drive it: a real envelope and keystore, the real second step
 * through {@see SecondStepDoubles}, and the doubles of every other port.
 *
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects") the real verifier, algorithms, envelope, keystore and doubles
 */
trait DrivesTheTotpDisable
{
    private const string NOW = '2041-03-07T10:15:20+00:00';

    private const string PASSWORD = 'the-current-password';

    private const string SECRET = 'twenty-bytes-secret!';

    private const string KEK = '0123456789abcdef0123456789abcdef';

    private const string OTHER_ADMIN_ID = '0190f500-0000-7000-8000-0000000000a9';

    private const string OTHER_ADMIN_EMAIL = 'other-admin@erpify.test';

    private InMemoryKeystore $keystore;

    private TotpSecretVault $vault;

    private RecordingAuditLogger $audit;

    private InlineTransactionManager $transactions;

    private RecordingSecondStepNoticeEmailSender $emails;

    private function useCase(
        InMemoryTotpFactorRepository $factors,
        ?Keystore $keystore = null,
        ?InMemoryUserRepository $users = null,
        ?ProveCurrentPassword $proof = null,
        ?AdministratorAddressBook $addresses = null,
    ): DisableTotpFactor {
        $notices = new SendSecondStepNoticeEmailBestEffort($this->emails, new NullLogger());

        return new DisableTotpFactor(
            $users ?? new InMemoryUserRepository($this->identity()),
            $factors,
            $proof ?? SecondStepDoubles::proveCurrentPassword($factors, $this->vault),
            $keystore ?? $this->keystore,
            $this->audit,
            $notices,
            new AlertOtherAdministratorsBestEffort(
                $addresses ?? new FixedSecondStepNoticeDirectory([], [
                    UserMother::DEFAULT_ID => UserMother::DEFAULT_EMAIL,
                    self::OTHER_ADMIN_ID => self::OTHER_ADMIN_EMAIL,
                ]),
                $notices,
                new NullLogger(),
            ),
            $this->transactions,
        );
    }

    /**
     * An enabled factor holding recovery codes and hard-locked, and one of its recovery codes.
     *
     * @return array{InMemoryTotpFactorRepository, string}
     */
    private function lockedFactorAndARecoveryCode(): array
    {
        $factor = $this->enabledFactor();
        $issued = (new CrockfordRecoveryCodeAlgorithm())->issue(self::SECRET);
        $factor->replaceRecoveryCodes($issued->digests, $this->now());

        for ($refusal = 0; $refusal < TotpFactor::MAX_FAILED_CODES; ++$refusal) {
            $factor->recordRefusedCode($this->now());
        }

        return [new InMemoryTotpFactorRepository($factor), $issued->codes[0] ?? ''];
    }

    private function enabledFactor(): TotpFactor
    {
        $factor = TotpFactorMother::pendingFor(
            sealedSecret: $this->vault->seal(TotpFactorMother::DEFAULT_SCOPE_ID, UserMother::DEFAULT_ID, self::SECRET),
        );
        $factor->enable($this->step() - 5, $this->now());

        return $factor;
    }

    /**
     * @return Closure(HashedPassword): bool
     */
    private function password(bool $correct): Closure
    {
        return static fn (HashedPassword $stored): bool => $correct && self::PASSWORD === $stored->toString();
    }

    private function identity(): User
    {
        return UserMother::create(password: HashedPassword::fromHash(self::PASSWORD));
    }

    private function scope(): EncryptionScopeId
    {
        return TotpSecretVault::scopeOf(TotpFactorMother::DEFAULT_SCOPE_ID);
    }

    private function currentCode(): string
    {
        return (new Rfc6238TotpAlgorithm())->codeAt(self::SECRET, $this->step());
    }

    private function wrongCode(): string
    {
        $algorithm = new Rfc6238TotpAlgorithm();
        $window = [
            $algorithm->codeAt(self::SECRET, $this->step() - 1),
            $algorithm->codeAt(self::SECRET, $this->step()),
            $algorithm->codeAt(self::SECRET, $this->step() + 1),
        ];

        return \in_array('000000', $window, true) ? '111111' : '000000';
    }

    private function step(): int
    {
        return \intdiv($this->now()->getTimestamp(), Rfc6238TotpAlgorithm::PERIOD_SECONDS);
    }

    private function now(): DateTimeImmutable
    {
        return new DateTimeImmutable(self::NOW);
    }
}
