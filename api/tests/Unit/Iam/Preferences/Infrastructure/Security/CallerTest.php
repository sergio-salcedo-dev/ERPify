<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Iam\Preferences\Infrastructure\Security;

use Erpify\Iam\Preferences\Infrastructure\Security\Caller;
use Erpify\Shared\Audit\Application\ActorContextFactory;
use Erpify\Shared\Audit\Domain\ActorContext;
use Erpify\Shared\Uuid\Domain\Uuid;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

/**
 * @internal
 */
#[CoversClass(Caller::class)]
final class CallerTest extends TestCase
{
    public function testASignedInPersonIsNamedByTheirId(): void
    {
        $userId = Uuid::generate();

        $this->assertSame($userId, $this->callerFor(ActorContext::forUser($userId))->userId());
    }

    #[DataProvider('actorsThatAreNotAPerson')]
    public function testAnActorThatIsNotAPersonIsRefused(ActorContext $actor): void
    {
        $this->expectException(AccessDeniedException::class);

        $this->callerFor($actor)->userId();
    }

    /**
     * @return iterable<string, array{ActorContext}>
     */
    public static function actorsThatAreNotAPerson(): iterable
    {
        yield 'anonymous' => [ActorContext::anonymous()];
        yield 'the system' => [ActorContext::system()];
        yield 'an API key' => [ActorContext::forApiKey('0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5b')];
    }

    private function callerFor(ActorContext $actor): Caller
    {
        return new Caller(new readonly class($actor) implements ActorContextFactory {
            public function __construct(private ActorContext $actor)
            {
            }

            #[Override]
            public function current(): ActorContext
            {
                return $this->actor;
            }
        });
    }
}
