<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Shared\Correlation\Fixtures;

use Erpify\Shared\Correlation\Application\CorrelationContext;
use Override;
use RuntimeException;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Middleware\MiddlewareInterface;
use Symfony\Component\Messenger\Middleware\StackInterface;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;

/**
 * Fails every delivery before the rest of the bus sees it, recording the correlation id each attempt ran
 * under. A dispatch passes through untouched.
 *
 * @internal
 */
final class FailsOnReceiptMiddleware implements MiddlewareInterface
{
    /**
     * @var list<string>
     */
    public array $seen = [];

    public function __construct(private readonly CorrelationContext $correlation)
    {
    }

    #[Override]
    public function handle(Envelope $envelope, StackInterface $stack): Envelope
    {
        if ($envelope->last(ReceivedStamp::class) instanceof ReceivedStamp) {
            $this->seen[] = $this->correlation->current();

            throw new RuntimeException('a middleware ahead of the stamping one failed');
        }

        return $stack->next()->handle($envelope, $stack);
    }
}
