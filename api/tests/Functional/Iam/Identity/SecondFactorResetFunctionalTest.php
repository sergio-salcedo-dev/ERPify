<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Iam\Identity;

use Erpify\Iam\Identity\Application\ResetSecondFactor;
use Erpify\Iam\Identity\Application\TotpSecretVault;
use Erpify\Iam\Identity\Infrastructure\Controller\UserResetSecondFactorController;
use Erpify\Iam\Identity\Infrastructure\Http\UserResourceMapper;
use Erpify\Shared\Audit\Application\SubjectErasureReconciler;
use Erpify\Shared\Uuid\Domain\Uuid;
use Erpify\Tests\Functional\AuthenticatesFunctionalRequests;
use Erpify\Tests\Functional\ResolvesContainerServices;
use Erpify\Tests\Functional\SeedsAnOrganizationMember;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Resetting another identity's second factor through the real route: the caller's own password, and the caller's own
 * code when the caller holds a factor, before anything about the target is read; then the target's factor row, its
 * recovery codes and its key go in one transaction with every session of the target, the key labelled
 * `credential-retired` so the subject-erasure reconciler leaves it out, and the owner is mailed. Afterwards the target
 * signs in with the password alone and may enrol again.
 *
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects") the route, the factor row, the keystore, the sessions, the mailer
 *                                                   and the reconciler the reset answers to
 */
#[CoversClass(UserResetSecondFactorController::class)]
#[CoversClass(ResetSecondFactor::class)]
#[CoversClass(UserResourceMapper::class)]
final class SecondFactorResetFunctionalTest extends WebTestCase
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

    public function testAnotherAdministratorResetsTheFactorEndsTheTargetsSessionsAndRetiresItsKey(): void
    {
        $this->seat($this->targetId);
        $this->seatSessionOf($this->targetId);
        $scope = TotpSecretVault::scopeOf($this->scopeIdOf($this->targetId))->toString();
        $this->assertSame([true, false], $this->secondFactorShownByTheDetail(), 'enabled and not locked');

        $this->reset($this->targetId, self::ADMIN_PASSWORD);

        $this->assertStatus(Response::HTTP_NO_CONTENT);
        $this->assertSame(0, $this->factorRowsOf($this->targetId), 'the factor row, its codes with it, is deleted');
        $this->assertSame('credential-retired', $this->destroyReasonOf($scope), 'its key is destroyed with it');
        $this->assertSame(0, $this->activeSessionsOf($this->targetId), 'every session of the target is ended');
        $this->assertSame(1, $this->resetRowsActedBy($this->adminId));
        $this->assertNotContains(
            $scope,
            $this->service(SubjectErasureReconciler::class)->unreconciledScopes(),
            'a reset erased nobody, so its tombstone owes the reconciler no evidence',
        );

        $notice = $this->mailTo($this->targetEmail, self::RESET_SUBJECT);
        $this->assertStringContainsString('every session signed in to the account was ended', $notice);
        $this->assertCount(0, $this->mailsTitled(self::ALERT_SUBJECT), 'the target holds no ADMIN: nobody is alerted');

        $this->assertSame([false, false], $this->secondFactorShownByTheDetail());
    }

    public function testTheTargetThenSignsInWithThePasswordAlone(): void
    {
        $this->seat($this->targetId);

        $this->reset($this->targetId, self::ADMIN_PASSWORD);
        $this->assertStatus(Response::HTTP_NO_CONTENT);

        $this->client->getCookieJar()->clear();
        $this->client->request(
            Request::METHOD_POST,
            '/api/v1/backoffice/login',
            server: [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_ACCEPT' => 'application/json',
                'HTTP_ORIGIN' => 'http://localhost',
            ],
            content: \json_encode(
                ['email' => $this->targetEmail, 'password' => self::TARGET_PASSWORD],
                JSON_THROW_ON_ERROR,
            ),
        );

        $this->assertStatus(Response::HTTP_NO_CONTENT);
        $this->assertSame(1, $this->activeSessionsOf($this->targetId));

        // And the owner may enrol again, behind the password alone: a fresh factor under a fresh key.
        $this->client->request(
            Request::METHOD_POST,
            '/api/v1/me/second-factor/totp',
            server: ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'],
            content: \json_encode(['currentPassword' => self::TARGET_PASSWORD], JSON_THROW_ON_ERROR),
        );

        $this->assertStatus(Response::HTTP_CREATED);
        $this->assertSame(1, $this->factorRowsOf($this->targetId));
        $this->seatedScopes[] = TotpSecretVault::scopeOf($this->scopeIdOf($this->targetId))->toString();
    }

    /**
     * The caller's own factor is part of the proof: its password alone is refused, and the target is untouched.
     */
    public function testACallerHoldingAFactorMustProveItsCode(): void
    {
        $this->seat($this->adminId);
        $this->seat($this->targetId);

        $this->reset($this->targetId, self::ADMIN_PASSWORD);

        $this->assertStatus(Response::HTTP_FORBIDDEN);
        $this->assertStringContainsString('invalid-second-factor-code', $this->content());
        $this->assertSame(1, $this->factorRowsOf($this->targetId));

        $this->reset($this->targetId, self::ADMIN_PASSWORD, $this->currentFactorCode());

        $this->assertStatus(Response::HTTP_NO_CONTENT);
        $this->assertSame(0, $this->factorRowsOf($this->targetId));
    }

    /**
     * Refused even with the caller's password and own code: aimed at oneself the reset would be the disable without a
     * code of the factor it removes.
     */
    public function testASelfResetIsRefusedAndRemovesNothing(): void
    {
        $this->seat($this->adminId);

        $this->reset($this->adminId, self::ADMIN_PASSWORD, $this->currentFactorCode());

        $this->assertStatus(Response::HTTP_CONFLICT);
        $this->assertStringContainsString('self-second-factor-reset-forbidden', $this->content());
        $this->assertSame(1, $this->factorRowsOf($this->adminId));
        $this->assertSame(0, $this->resetRowsActedBy($this->adminId));
        $this->assertSame(1, $this->selfRefusalRowsOf($this->adminId), 'the refusal leaves its security row');
    }

    public function testAWrongCallerPasswordIsRefusedBeforeTheTargetIsRead(): void
    {
        $this->seat($this->targetId);

        foreach ([$this->targetId, $this->adminId, 'not-a-uuid', Uuid::generate()] as $target) {
            $this->reset($target, 'not-the-password');

            $this->assertStatus(Response::HTTP_FORBIDDEN);
            $this->assertStringContainsString('invalid-current-password', $this->content());
        }

        $this->assertSame(1, $this->factorRowsOf($this->targetId));
    }

    public function testAProvenCallerIsToldOfAnAbsentFactorAnAbsentIdentityAndAMalformedId(): void
    {
        $this->reset($this->targetId, self::ADMIN_PASSWORD);
        $this->assertStatus(Response::HTTP_CONFLICT);
        $this->assertStringContainsString('second-factor-not-enrolled', $this->content());

        $this->reset(Uuid::generate(), self::ADMIN_PASSWORD);
        $this->assertStatus(Response::HTTP_NOT_FOUND);
        $this->assertStringContainsString('user-not-found', $this->content());

        $this->reset('not-a-uuid', self::ADMIN_PASSWORD);
        $this->assertStatus(Response::HTTP_BAD_REQUEST);
        $this->assertStringContainsString('invalid-uuid', $this->content());
    }

    public function testAnIdentityWithoutThePermissionIsRefused(): void
    {
        $this->seat($this->targetId);
        $this->authenticateClient($this->client);

        $this->reset($this->targetId, self::ADMIN_PASSWORD);

        $this->assertStatus(Response::HTTP_FORBIDDEN);
        $this->assertStringContainsString('forbidden', $this->content());
        $this->assertSame(1, $this->factorRowsOf($this->targetId));
    }
}
