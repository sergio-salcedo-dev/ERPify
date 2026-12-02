<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Iam\Identity\Application;

use Erpify\Iam\Identity\Application\DisableTotpFactor;
use Erpify\Iam\Identity\Application\TotpSecretVault;
use Erpify\Iam\Identity\Application\UntoldSecondStepFacts;
use Erpify\Iam\Identity\Domain\HashedPassword;
use Erpify\Shared\Access\Domain\Role;
use Erpify\Shared\Clock\Domain\SystemClock;
use Erpify\Shared\Crypto\Infrastructure\ScopeKeyring;
use Erpify\Shared\Crypto\Infrastructure\SodiumEnvelopeEncryptor;
use Erpify\Tests\Double\Clock\FixedClock;
use Erpify\Tests\Unit\Iam\Identity\Domain\Entity\Mother\UserMother;
use Erpify\Tests\Unit\Shared\Audit\Infrastructure\Double\RecordingAuditLogger;
use Erpify\Tests\Unit\Shared\Crypto\InMemoryKeystore;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * What a disable tells the other active administrators: nothing. A lock nobody had told them about was owed to them
 * by the refusal that locked it, in a row of its own that neither the recovery code proving the disable nor the
 * deletion of the factor reaches, so the disable has no administrators' alert to send or to lose; its owner's notice
 * still reports the lock as untold to its owner.
 *
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects") the real verifier, algorithms, envelope, keystore and doubles
 */
#[CoversClass(DisableTotpFactor::class)]
final class DisableTotpFactorAdministratorAlertTest extends TestCase
{
    use DrivesTheTotpDisable;

    protected function setUp(): void
    {
        parent::setUp();
        SystemClock::set(FixedClock::at(self::NOW));
        $this->keystore = new InMemoryKeystore();
        $this->vault = new TotpSecretVault(new SodiumEnvelopeEncryptor(new ScopeKeyring($this->keystore, self::KEK)));
        $this->audit = new RecordingAuditLogger();
        $this->transactions = new InlineTransactionManager();
        $this->emails = new RecordingSecondStepNoticeEmailSender();
    }

    #[Test]
    public function anAdministratorsDisableMailsTheOwnerAloneAndReportsTheUntoldLock(): void
    {
        [$factors, $code] = $this->lockedFactorAndARecoveryCode();
        $owner = UserMother::create(password: HashedPassword::fromHash(self::PASSWORD), roles: [Role::ADMIN]);

        $this->useCase($factors, users: new InMemoryUserRepository($owner))
            ->disable(UserMother::DEFAULT_ID, $this->password(true), $code)
        ;

        $this->assertSame(
            ['disabled ' . UserMother::DEFAULT_EMAIL],
            $this->emails->sent,
            'no administrator is mailed from the request',
        );
        $this->assertSame(
            [true],
            \array_map(static fn (UntoldSecondStepFacts $facts): bool => $facts->lockUntold, $this->emails->untold),
        );
    }

    #[Test]
    public function aMembersLockLiftedByTheCodeThatDisablesIsToldToItsOwnerAlone(): void
    {
        [$factors, $code] = $this->lockedFactorAndARecoveryCode();

        $this->useCase($factors)->disable(UserMother::DEFAULT_ID, $this->password(true), $code);

        $this->assertSame(['disabled ' . UserMother::DEFAULT_EMAIL], $this->emails->sent);
    }
}
