<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Iam\Identity\Infrastructure\Security;

use Erpify\Iam\Identity\Infrastructure\Security\CanonicalLoginRateLimiter;
use Erpify\Iam\Identity\Infrastructure\Security\PasswordRecoveryThrottle;
use Erpify\Iam\Identity\Infrastructure\Security\RateLimiterRecoveryThrottleAuditBudget;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\CacheStorage;
use Symfony\Component\Security\Http\SecurityRequestAttributes;

/**
 * What the limiters over an address leave in their store. The store is a file no erasure reaches, and it holds the
 * window with the key inside: hashing the name of the entry, which the storage does, does not take the key out of it.
 *
 * @internal
 */
#[CoversNothing]
final class LimiterKeysOfAnAddressTest extends TestCase
{
    private const string ADDRESS = 'somebody.known@erpify.test';

    private const string CLIENT = '203.0.113.77';

    private ArrayAdapter $store;

    protected function setUp(): void
    {
        $this->store = new ArrayAdapter();
    }

    #[Test]
    public function theStoreOfTheRecoveryBudgetsDoesNotCarryTheAddress(): void
    {
        $throttle = new PasswordRecoveryThrottle($this->limiter(), $this->limiter(), 'secret');
        $throttle->allowRequest(self::ADDRESS);
        $audit = new RateLimiterRecoveryThrottleAuditBudget($this->limiter(), 'secret');
        $audit->claimFor(self::ADDRESS);

        $this->assertStoredWithoutTheAddress();
    }

    #[Test]
    public function theStoreOfTheSignInBudgetsDoesNotCarryTheAddressNorTheClient(): void
    {
        $request = Request::create('/', server: ['REMOTE_ADDR' => self::CLIENT]);
        $request->attributes->set(SecurityRequestAttributes::LAST_USERNAME, self::ADDRESS);

        $signIn = new CanonicalLoginRateLimiter($this->limiter(), $this->limiter(), 'secret');
        $signIn->consume($request);

        $this->assertStoredWithoutTheAddress();
    }

    private function assertStoredWithoutTheAddress(): void
    {
        $stored = \serialize($this->store->getValues());

        $this->assertStringContainsString('SlidingWindow', $stored, 'nothing was stored, so nothing was read');
        $this->assertStringNotContainsString('somebody.known', $stored);
        $this->assertStringNotContainsString(self::CLIENT, $stored);
    }

    private function limiter(): RateLimiterFactory
    {
        return new RateLimiterFactory(
            ['id' => 'probe', 'policy' => 'sliding_window', 'limit' => 5, 'interval' => '1 hour'],
            new CacheStorage($this->store),
        );
    }
}
