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
 * What a disable tells the other active administrators after its commit: a lock nobody had been told about, which
 * a recovery code lifted on its way to proving the disable and which the deleted row can no longer owe them — for an
 * `ADMIN` only, and never at the price of failing the committed disable.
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

    /**
     * A recovery code that lifts a lock nobody was told about, and then proves the disable, would retire the
     * administrators' alert with the row: for an `ADMIN` the disable sends it after the commit, as the tick would have.
     */
    #[Test]
    public function anAdministratorsLockLiftedByTheCodeThatDisablesIsAlertedToTheOtherAdministrators(): void
    {
        [$factors, $code] = $this->lockedFactorAndARecoveryCode();
        $owner = UserMother::create(password: HashedPassword::fromHash(self::PASSWORD), roles: [Role::ADMIN]);

        $this->useCase($factors, users: new InMemoryUserRepository($owner))
            ->disable(UserMother::DEFAULT_ID, $this->password(true), $code)
        ;

        $this->assertSame(
            ['disabled ' . UserMother::DEFAULT_EMAIL, 'alert ' . self::OTHER_ADMIN_EMAIL],
            $this->emails->sent,
            'the owner is told by the disable notice, every other active administrator by the alert',
        );
        $this->assertSame(
            [true],
            \array_map(static fn (UntoldSecondStepFacts $facts): bool => $facts->lockUntold, $this->emails->untold),
        );
    }

    /**
     * The disable has committed when the alert is read: an address book that cannot be read is reported, never thrown,
     * so the disable does not answer 500 after it happened.
     */
    #[Test]
    public function anUnreadableAddressBookNeverFailsTheCommittedDisable(): void
    {
        [$factors, $code] = $this->lockedFactorAndARecoveryCode();
        $owner = UserMother::create(password: HashedPassword::fromHash(self::PASSWORD), roles: [Role::ADMIN]);

        $users = new InMemoryUserRepository($owner);

        $this->useCase($factors, users: $users, addresses: new UnreadableAdministratorAddressBook())
            ->disable(UserMother::DEFAULT_ID, $this->password(true), $code)
        ;

        $this->assertSame(['disabled ' . UserMother::DEFAULT_EMAIL], $this->emails->sent);
        $this->assertFalse($factors->hasEnabledFactor(UserMother::DEFAULT_ID));
    }

    #[Test]
    public function aMembersLockLiftedByTheCodeThatDisablesIsToldToItsOwnerAlone(): void
    {
        [$factors, $code] = $this->lockedFactorAndARecoveryCode();

        $this->useCase($factors)->disable(UserMother::DEFAULT_ID, $this->password(true), $code);

        $this->assertSame(['disabled ' . UserMother::DEFAULT_EMAIL], $this->emails->sent);
    }
}
