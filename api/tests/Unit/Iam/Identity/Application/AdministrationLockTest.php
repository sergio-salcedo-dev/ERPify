<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Iam\Identity\Application;

use Erpify\Iam\Identity\Application\AdministrationLock;
use Erpify\Iam\Identity\Domain\Exception\AdministrationNoLongerHeld;
use Erpify\Shared\Audit\Domain\ActorContext;
use Erpify\Tests\Unit\Shared\Audit\Infrastructure\Double\FixedActorContextFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[CoversClass(AdministrationLock::class)]
#[CoversClass(AdministrationNoLongerHeld::class)]
final class AdministrationLockTest extends TestCase
{
    private const string ADMINISTRATOR = '0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4aa1';

    private const string OUT_OF_SERVICE = '0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4aa2';

    private const string SOMEBODY_ELSE = '0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4aa3';

    #[DataProvider('provideWhoeverAdministersNowGoesOnCases')]
    public function testWhoeverAdministersNowGoesOn(ActorContext $actor): void
    {
        $directory = $this->directory();

        (new AdministrationLock($directory, new FixedActorContextFactory($actor)))->take();

        $this->assertSame(1, $directory->setLocksTaken);
    }

    /**
     * @return iterable<string, array{ActorContext}>
     */
    public static function provideWhoeverAdministersNowGoesOnCases(): iterable
    {
        yield 'an administrator' => [ActorContext::forUser(self::ADMINISTRATOR)];
        yield 'an administrator, id re-cased' => [ActorContext::forUser(\strtoupper(self::ADMINISTRATOR))];
        yield 'the console' => [ActorContext::system()];
    }

    #[DataProvider('provideNobodyElseDoesCases')]
    public function testNobodyElseDoes(ActorContext $actor): void
    {
        $directory = $this->directory();

        try {
            (new AdministrationLock($directory, new FixedActorContextFactory($actor)))->take();
            $this->fail('Expected AdministrationNoLongerHeld.');
        } catch (AdministrationNoLongerHeld $administrationNoLongerHeld) {
            $this->assertSame('administration-no-longer-held', $administrationNoLongerHeld->type());
            $this->assertSame(1, $directory->setLocksTaken, 'asked before the lock, the answer could change after it');
        }
    }

    /**
     * An API key's id names the key and never a person, whatever it is spelled like.
     *
     * @return iterable<string, array{ActorContext}>
     */
    public static function provideNobodyElseDoesCases(): iterable
    {
        yield 'somebody without the role' => [ActorContext::forUser(self::SOMEBODY_ELSE)];
        yield 'an administrator who may not work' => [ActorContext::forUser(self::OUT_OF_SERVICE)];
        yield 'an api key' => [ActorContext::forApiKey(self::ADMINISTRATOR)];
        yield 'nobody signed in' => [ActorContext::anonymous()];
    }

    private function directory(): InMemoryActiveAdministratorDirectory
    {
        return new InMemoryActiveAdministratorDirectory([self::ADMINISTRATOR => true, self::OUT_OF_SERVICE => false]);
    }
}
