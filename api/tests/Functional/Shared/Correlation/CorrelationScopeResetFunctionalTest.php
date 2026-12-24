<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Shared\Correlation;

use Erpify\Shared\Correlation\Application\CorrelationContext;
use Erpify\Shared\Correlation\Infrastructure\ScopedCorrelationContext;
use Erpify\Shared\Http\Infrastructure\CorrelationIdListener;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * One kernel serving several requests, as FrankenPHP's worker mode runs it: nothing the correlation
 * context held for one request, or between two, is answered during or after the next.
 *
 * @internal
 */
#[CoversClass(ScopedCorrelationContext::class)]
final class CorrelationScopeResetFunctionalTest extends WebTestCase
{
    #[Test]
    public function aLongLivedKernelCarriesNoIdFromOneRequestIntoTheNext(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $correlation = self::getContainer()->get(CorrelationContext::class);
        $this->assertInstanceOf(CorrelationContext::class, $correlation);

        $beforeAnyRequest = $correlation->current();

        $client->request('GET', '/api/v1/health');
        $first = $client->getResponse()->headers->get(CorrelationIdListener::HEADER_NAME);
        $afterFirst = $correlation->current();

        $client->request('GET', '/api/v1/health');
        $second = $client->getResponse()->headers->get(CorrelationIdListener::HEADER_NAME);
        $afterSecond = $correlation->current();

        $this->assertIsString($first);
        $this->assertIsString($second);
        $this->assertNotSame($first, $second, 'two requests answered one correlation id');
        $this->assertNotContains($afterFirst, [$first, $second], 'a finished request is still being answered');
        $this->assertNotContains($afterSecond, [$first, $second], 'a finished request is still being answered');
        $this->assertNotSame(
            $beforeAnyRequest,
            $afterSecond,
            'the id minted outside a request survived the reset the kernel runs before serving the next one',
        );
    }
}
