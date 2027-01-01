<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Iam\Identity;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Erpify\Iam\Identity\Application\RecordLockoutNoticeAuditBestEffort;
use Erpify\Iam\Identity\Application\VerifySecondStep;
use Erpify\Iam\Identity\Domain\Entity\User;
use Erpify\Iam\Identity\Infrastructure\Security\RecoveryBudgetKey;
use Erpify\Tests\Double\Tenancy\FixedTenantContext;
use Erpify\Tests\Functional\AuthenticatesFunctionalRequests;
use Erpify\Tests\Functional\ResolvesContainerServices;
use Erpify\Tests\Functional\SeedsAnOrganizationMember;
use Erpify\Tests\Support\Database\OwnerConnection;
use Override;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;

/**
 * Which organization's trail a `security` row about one person is in, read under the application's own role: the
 * person's, whoever's browser it happened in and even when nobody is signed in.
 *
 * @internal
 */
#[CoversNothing]
final class IdentityAuditOrganizationFunctionalTest extends WebTestCase
{
    use AuthenticatesFunctionalRequests;
    use ResolvesContainerServices;
    use SeatsAnEnabledSecondFactor;
    use SeedsAnOrganizationMember;

    private const string MEMBER_ID = '0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4b91';

    private const string MEMBER_EMAIL = 'audited-member@erpify.test';

    private KernelBrowser $client;

    private string $organizationId;

    #[Override]
    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
        $this->seatOrganization(FixedTenantContext::OTHER_ORGANIZATION_ID);
        $this->seedAnOrganizationMember(self::MEMBER_ID, self::MEMBER_EMAIL, 'audited-member-password');
        // Not the organization the functional session is admitted under, so a row of that one is told apart.
        $this->organizationId = FixedTenantContext::OTHER_ORGANIZATION_ID;
        $this->owner()->executeStatement(
            'UPDATE membership SET organization_id = ? WHERE user_id = ?',
            [$this->organizationId, self::MEMBER_ID],
        );
        $this->service(EntityManagerInterface::class)->clear();
        $this->owner()->executeStatement('DELETE FROM audit_log WHERE resource_id = ?', [self::MEMBER_ID]);
    }

    protected function tearDown(): void
    {
        $this->owner()->executeStatement('DELETE FROM audit_log WHERE resource_id = ?', [self::MEMBER_ID]);
        $this->forgetFactorOf(self::MEMBER_ID);
        $this->forgetTheOrganizationMember(self::MEMBER_ID, self::MEMBER_EMAIL);
        parent::tearDown();
    }

    #[Test]
    public function theLockoutOfAMemberIsInTheTrailOfTheirOrganization(): void
    {
        $this->owner()->executeStatement(
            'UPDATE identity_user SET failed_attempts = ? WHERE id = ?',
            [User::MAX_FAILED_ATTEMPTS - 1, self::MEMBER_ID],
        );

        $this->post('/api/v1/backoffice/login', ['email' => self::MEMBER_EMAIL, 'password' => 'wrong-password']);

        $this->assertResponseStatusCodeSame(401);
        $this->assertSame([$this->organizationId], $this->organizationsOf('USER_LOCKED'));
    }

    /** The act is answered the same whatever the trail can say about it. */
    #[Test]
    public function theLockoutOfSomebodyWithoutAMembershipIsInNobodysTrail(): void
    {
        $this->owner()->executeStatement('DELETE FROM membership WHERE user_id = ?', [self::MEMBER_ID]);
        $this->service(EntityManagerInterface::class)->clear();
        $this->owner()->executeStatement(
            'UPDATE identity_user SET failed_attempts = ? WHERE id = ?',
            [User::MAX_FAILED_ATTEMPTS - 1, self::MEMBER_ID],
        );

        $this->post('/api/v1/backoffice/login', ['email' => self::MEMBER_EMAIL, 'password' => 'wrong-password']);

        $this->assertResponseStatusCodeSame(401);
        $this->assertSame([null], $this->organizationsOf('USER_LOCKED'));
    }

    #[Test]
    public function aThrottledRecoveryOfAMemberIsInTheirTrailAndNotInThatOfTheBrowsersSession(): void
    {
        $limiter = self::getContainer()->get('limiter.password_recovery_per_email');
        $this->assertInstanceOf(RateLimiterFactoryInterface::class, $limiter);
        $secret = self::getContainer()->getParameter('kernel.secret');
        $this->assertIsString($secret);
        $key = RecoveryBudgetKey::hashed(self::MEMBER_EMAIL, $secret);
        $limiter->create($key)->reset();

        while ($limiter->create($key)->consume()->isAccepted()) {
            // The budget of the address, spent.
        }

        $this->authenticateClient($this->client);
        $this->post('/api/v1/backoffice/forgot-password', ['email' => self::MEMBER_EMAIL]);

        $this->assertResponseStatusCodeSame(202);
        $this->assertSame([$this->organizationId], $this->organizationsOf('PASSWORD_RECOVERY_THROTTLED'));
    }

    #[Test]
    public function aRefusedCodeOfAMemberIsInTheirTrail(): void
    {
        $this->seatEnabledFactor(self::MEMBER_ID);

        $this->service(VerifySecondStep::class)->verifyActive(self::MEMBER_ID, '000000');

        $this->assertSame([$this->organizationId], $this->organizationsOf('SECOND_FACTOR_CODE_REFUSED'));
    }

    #[Test]
    public function whatASweepToldAMemberIsInTheirTrail(): void
    {
        $this->service(RecordLockoutNoticeAuditBestEffort::class)->record(self::MEMBER_ID, null);

        $this->assertSame([$this->organizationId], $this->organizationsOf('ACCOUNT_LOCKOUT_NOTIFIED'));
    }

    /**
     * @return list<mixed>
     */
    private function organizationsOf(string $action): array
    {
        return $this->owner()->fetchFirstColumn(
            'SELECT organization_id FROM audit_log WHERE action = ? AND resource_id = ?',
            [$action, self::MEMBER_ID],
        );
    }

    private function owner(): Connection
    {
        return OwnerConnection::beside($this->service(Connection::class));
    }

    /**
     * @param array<string, string> $body
     */
    private function post(string $uri, array $body): void
    {
        $this->client->request(
            'POST',
            $uri,
            server: ['CONTENT_TYPE' => 'application/json', 'HTTP_ORIGIN' => 'http://localhost'],
            content: \json_encode($body, JSON_THROW_ON_ERROR),
        );
    }
}
