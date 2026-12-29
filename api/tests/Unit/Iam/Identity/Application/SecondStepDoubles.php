<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Iam\Identity\Application;

use Erpify\Iam\Identity\Application\ProveCurrentPassword;
use Erpify\Iam\Identity\Application\ProveSecondStepAtSignIn;
use Erpify\Iam\Identity\Application\TotpSecretVault;
use Erpify\Iam\Identity\Application\VerifySecondStep;
use Erpify\Iam\Identity\Domain\Entity\User;
use Erpify\Iam\Identity\Domain\Repository\TotpFactorRepository;
use Erpify\Iam\Identity\Domain\Repository\UserRepository;
use Erpify\Iam\Identity\Infrastructure\Security\CrockfordRecoveryCodeAlgorithm;
use Erpify\Iam\Identity\Infrastructure\Security\Rfc6238TotpAlgorithm;
use Erpify\Shared\Audit\Application\AuditLogger;
use Erpify\Shared\Clock\Domain\SystemClock;
use Erpify\Shared\Crypto\Infrastructure\ScopeKeyring;
use Erpify\Shared\Crypto\Infrastructure\SodiumEnvelopeEncryptor;
use Erpify\Tests\Double\Clock\FixedClock;
use Erpify\Tests\Unit\Iam\Identity\Domain\Entity\Mother\UserMother;
use Erpify\Tests\Unit\Shared\Audit\Infrastructure\Double\RecordingAuditLogger;
use Erpify\Tests\Unit\Shared\Crypto\InMemoryKeystore;

/**
 * The second-step collaborators the use-case and controller tests need when the subject re-proves a password: by
 * default an identity with no factor, so the code step answers "not required" and the test reads as it did before
 * the step existed. Built from the real algorithm, envelope and verifier rather than doubled, so a test that does
 * seat an enabled factor exercises the same code the application runs.
 *
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects") it assembles the real verifier, algorithm, envelope and
 *                                                   repositories so tests need not
 */
final class SecondStepDoubles
{
    public const string KEK = '0123456789abcdef0123456789abcdef';

    private function __construct()
    {
    }

    public static function vault(): TotpSecretVault
    {
        return new TotpSecretVault(new SodiumEnvelopeEncryptor(new ScopeKeyring(new InMemoryKeystore(), self::KEK)));
    }

    /**
     * The verifier reads the identity under its own row lock. By default it is handed a repository of its own whose
     * locked read answers an `ACTIVE` identity to any id, so a race a test stages on the subject's repository (a row
     * gone under the lock, a rival write at the locked re-fetch, a count of locked reads) fires where the subject
     * re-fetches and not at the second step; a test asserting the lock order across both passes its own.
     */
    public static function verifier(
        TotpFactorRepository $factors = new InMemoryTotpFactorRepository(),
        ?TotpSecretVault $vault = null,
        RecordingSecondFactorCodeBudget $budget = new RecordingSecondFactorCodeBudget(),
        AuditLogger $auditLogger = new RecordingAuditLogger(),
        ?UserRepository $users = null,
    ): VerifySecondStep {
        return new VerifySecondStep(
            $users ?? new InMemoryUserRepository(UserMother::create()),
            $factors,
            new Rfc6238TotpAlgorithm(),
            new CrockfordRecoveryCodeAlgorithm(),
            $vault ?? self::vault(),
            $budget,
            IdentityAudits::to($auditLogger),
            new InlineTransactionManager(),
            new FixedClock(SystemClock::now()),
            new InMemoryOwedAdministratorAlertRepository(),
        );
    }

    public static function proveCurrentPassword(
        TotpFactorRepository $factors = new InMemoryTotpFactorRepository(),
        ?TotpSecretVault $vault = null,
        ?UserRepository $users = null,
    ): ProveCurrentPassword {
        return new ProveCurrentPassword(self::verifier($factors, $vault, users: $users));
    }

    /**
     * The pre-session flows' second step over a repository of its own, which holds the identity only to answer the
     * locked check: a race a test stages on the flow's own repository (a row gone under the lock, a rival write at
     * the locked re-fetch) must fire where the flow re-fetches, not at the second step.
     */
    public static function proveSecondStepAtSignIn(
        TotpFactorRepository $factors = new InMemoryTotpFactorRepository(),
        ?TotpSecretVault $vault = null,
        ?User $identity = null,
    ): ProveSecondStepAtSignIn {
        return new ProveSecondStepAtSignIn(
            self::verifier($factors, $vault, users: new InMemoryUserRepository($identity ?? UserMother::create())),
        );
    }
}
