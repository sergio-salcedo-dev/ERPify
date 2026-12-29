<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Iam\Identity;

use Doctrine\DBAL\Connection;
use Erpify\Iam\Identity\Application\ResetSecondFactor;
use Erpify\Iam\Identity\Infrastructure\Controller\UserResetSecondFactorController;
use Erpify\Iam\Identity\Infrastructure\Messenger\Maintenance\DeliverOwedAdministratorAlertsHandler;
use Erpify\Iam\Identity\Infrastructure\Messenger\Maintenance\DeliverOwedAdministratorAlertsMessage;
use Erpify\Tests\Functional\AuthenticatesFunctionalRequests;
use Erpify\Tests\Functional\ResolvesContainerServices;
use Erpify\Tests\Functional\SeedsAnOrganizationMember;
use Erpify\Tests\Support\Database\OwnerConnection;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Mime\Email;

/**
 * The two parts of the administrative reset that reach beyond its target's row: a factor whose second step is locked
 * is reset only when the caller confirms it, and the owner is then told to change the password now; and an
 * administrator account's reset owes every other active administrator an alert, the caller included, delivered by
 * the maintenance tick with no account named.
 *
 * @internal
 */
#[CoversClass(UserResetSecondFactorController::class)]
#[CoversClass(ResetSecondFactor::class)]
final class SecondFactorResetConfirmationFunctionalTest extends WebTestCase
{
    use AuthenticatesFunctionalRequests;
    use DrivesTheAdministrativeReset;
    use ResolvesContainerServices;
    use SeatsAnEnabledSecondFactor;
    use SeedsAnOrganizationMember;

    #[Override]
    protected function setUp(): void
    {
        $this->seatTheResetScene();
    }

    protected function tearDown(): void
    {
        $this->clearTheResetScene();

        parent::tearDown();
    }

    /**
     * The reset is the one lift of the hard lock besides a recovery code, and a locked factor is reset only when the
     * caller confirms it (owner, 2026-11-30): the detail shows the lock, a reset without the confirmation answers 409
     * and changes nothing, and the confirmed one tells the owner to change the password now.
     */
    public function testALockedFactorIsResetOnlyWhenTheCallerConfirmsIt(): void
    {
        $this->seat($this->targetId);
        $this->lockSecondStepOf($this->targetId);
        $this->assertSame([true, true], $this->secondFactorShownByTheDetail());

        $this->reset($this->targetId, self::ADMIN_PASSWORD);

        $this->assertStatus(Response::HTTP_CONFLICT);
        $this->assertStringContainsString('second-factor-locked-confirmation-required', $this->content());
        $this->assertSame(1, $this->factorRowsOf($this->targetId));
        $this->assertSame(0, $this->resetRowsActedBy($this->adminId));

        $this->reset($this->targetId, self::ADMIN_PASSWORD, confirmLockedFactor: true);

        $this->assertStatus(Response::HTTP_NO_CONTENT);
        $this->assertSame(0, $this->factorRowsOf($this->targetId));
        $this->assertStringContainsString(
            'Change your password now',
            $this->mailTo($this->targetEmail, self::RESET_SUBJECT),
        );
    }

    /**
     * For an administrator account every other active administrator is alerted, the caller included; the target is
     * told as the owner, never alerted as an administrator, and no alert names the account. The alert is owed by the
     * reset's own transaction and leaves with the tick, never from the request.
     */
    public function testAnAdministratorTargetAlertsTheOtherActiveAdministratorsTheCallerIncluded(): void
    {
        OwnerConnection::beside($this->service(Connection::class))->executeStatement(
            'UPDATE membership SET roles = \'["ADMIN"]\' WHERE user_id = CAST(:id AS uuid)',
            ['id' => $this->targetId],
        );
        $this->seat($this->targetId);

        $this->reset($this->targetId, self::ADMIN_PASSWORD);

        $this->assertStatus(Response::HTTP_NO_CONTENT);
        $this->assertSame([], $this->mailsTitled(self::ALERT_SUBJECT), 'the request mailed an administrator');
        $this->assertSame(1, $this->owedResetAlertsAbout($this->targetId), 'the reset owed no alert');

        $this->service(DeliverOwedAdministratorAlertsHandler::class)(new DeliverOwedAdministratorAlertsMessage());

        $this->assertSame(0, $this->owedResetAlertsAbout($this->targetId), 'the delivered alert is still owed');
        $alert = $this->mailTo($this->adminEmail, self::ALERT_SUBJECT);
        $this->assertStringNotContainsString($this->targetEmail, $alert);
        $this->mailTo($this->targetEmail, self::RESET_SUBJECT);
        $this->assertSame(
            [],
            \array_filter(
                $this->mailsTitled(self::ALERT_SUBJECT),
                fn (Email $message): bool => $this->targetEmail === ($message->getTo()[0] ?? null)?->getAddress(),
            ),
        );
    }

    private function owedResetAlertsAbout(string $userId): int
    {
        $count = $this->service(Connection::class)->fetchOne(
            "SELECT count(*) FROM identity_owed_administrator_alert WHERE kind = 'factor-reset' "
            . 'AND user_id = CAST(:id AS uuid)',
            ['id' => $userId],
        );
        $this->assertIsNumeric($count);

        return (int) $count;
    }
}
