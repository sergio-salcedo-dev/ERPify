<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Iam\Invitation\Infrastructure\Security;

use Erpify\Iam\Invitation\Infrastructure\Security\InvitationCreateThrottle;
use Erpify\Shared\ErrorContract\Domain\Exception\RateLimitExceeded;
use Erpify\Shared\ErrorContract\Infrastructure\Http\RateLimitSnapshot;
use Erpify\Tests\Double\Tenancy\FixedTenantContext;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;

/**
 * @internal
 */
#[CoversClass(InvitationCreateThrottle::class)]
final class InvitationCreateThrottleTest extends TestCase
{
    private const string ADDRESS = 'invitee@erpify.test';

    private InMemoryStorage $storage;

    protected function setUp(): void
    {
        parent::setUp();
        $this->storage = new InMemoryStorage();
    }

    public function testEverySpellingOfOneAddressSpendsTheSameBucket(): void
    {
        $throttle = $this->throttle(1);
        $throttle->ensureWithinBudget(self::ADDRESS);
        $throttle->ensureWithinBudget('somebody-else@erpify.test');

        $this->expectException(RateLimitExceeded::class);
        $throttle->ensureWithinBudget('  INVITEE@erpify.test ');
    }

    /** Otherwise a refusal would say that somebody else has been inviting the address. */
    public function testWhatOneOrganizationSpendsIsNoOthers(): void
    {
        $this->throttle(1, FixedTenantContext::OTHER_ORGANIZATION_ID)->ensureWithinBudget(self::ADDRESS);
        $here = $this->throttle(1);
        $here->ensureWithinBudget(self::ADDRESS);

        $this->expectException(RateLimitExceeded::class);
        $here->ensureWithinBudget(self::ADDRESS);
    }

    public function testTheRefusalStampsTheRequestAndNamesNobody(): void
    {
        $request = Request::create('/api/v1/backoffice/invitations', Request::METHOD_POST);
        $throttle = $this->throttle(1, requestStack: new RequestStack([$request]));
        $throttle->ensureWithinBudget(self::ADDRESS);
        $this->assertNull(RateLimitSnapshot::readFrom($request));

        try {
            $throttle->ensureWithinBudget(self::ADDRESS);
            $this->fail('Expected RateLimitExceeded.');
        } catch (RateLimitExceeded $rateLimitExceeded) {
            $this->assertFalse(RateLimitSnapshot::readFrom($request)?->accepted);
            $this->assertStringNotContainsString(self::ADDRESS, $rateLimitExceeded->limiterKey);
            $this->assertStringNotContainsString(
                self::ADDRESS,
                \json_encode($rateLimitExceeded->context(), JSON_THROW_ON_ERROR),
            );
        }
    }

    private function throttle(
        int $limit,
        string $organizationId = FixedTenantContext::ORGANIZATION_ID,
        ?RequestStack $requestStack = null,
    ): InvitationCreateThrottle {
        return new InvitationCreateThrottle(
            new RateLimiterFactory(
                ['id' => 'per_address', 'policy' => 'sliding_window', 'limit' => $limit, 'interval' => '1 day'],
                $this->storage,
            ),
            $requestStack ?? new RequestStack(),
            new FixedTenantContext($organizationId),
            'test-kernel-secret',
        );
    }
}
