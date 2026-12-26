<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Shared\Http\Infrastructure;

use Erpify\Shared\Http\Infrastructure\Upload\RequestTimeLimit;
use Erpify\Shared\Http\Infrastructure\Upload\RestoreTimeLimitListener;
use Erpify\Tests\Double\Http\RecordingTimeLimit;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * The time limit a request armed does not reach the next one served by the same thread. On the CLI no limit is ever
 * changed, so what is read here is that every request asks for the configured one, before any other listener runs.
 *
 * @internal
 */
#[CoversClass(RestoreTimeLimitListener::class)]
final class RestoreTimeLimitListenerFunctionalTest extends WebTestCase
{
    #[Test]
    public function everyRequestStartsUnderTheConfiguredLimitWhateverItsRoute(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $timeLimit = new RecordingTimeLimit();
        self::getContainer()->set(RequestTimeLimit::class, $timeLimit);

        $client->request('GET', '/api/v1/me');
        $client->request('GET', '/api/v1/no-such-route');

        $this->assertSame(2, $timeLimit->restored);
    }

    #[Test]
    public function nothingRunsBeforeIt(): void
    {
        self::createClient();
        $dispatcher = self::getContainer()->get('event_dispatcher');
        $this->assertInstanceOf(EventDispatcherInterface::class, $dispatcher);
        $first = \array_first($dispatcher->getListeners(KernelEvents::REQUEST));

        $this->assertIsArray($first);
        $this->assertInstanceOf(RestoreTimeLimitListener::class, $first[0]);
    }
}
