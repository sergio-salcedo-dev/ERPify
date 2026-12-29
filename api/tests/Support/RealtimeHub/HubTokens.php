<?php

declare(strict_types=1);

namespace Erpify\Tests\Support\RealtimeHub;

use DateTimeImmutable;
use LogicException;
use Symfony\Component\Mercure\Debug\TraceableHub;
use Symfony\Component\Mercure\HubRegistry;
use Symfony\Component\Mercure\Jwt\Grant;
use Symfony\Component\Mercure\Jwt\TokenFactoryInterface;

/** Tokens signed as the hub accepts them: the application's own, and ones the application does not make. */
final readonly class HubTokens
{
    public function __construct(private HubRegistry $hubs)
    {
    }

    /** The one the application publishes with. */
    public function application(): string
    {
        $hub = $this->hubs->getHub();

        return $hub instanceof TraceableHub
            ? $hub->getProvider()->getJwt()
            : throw new LogicException('The hub of the test environment is the traceable one.');
    }

    public function allowing(string $action, string ...$topics): string
    {
        return $this->factory()->create([new Grant([$action], \array_values($topics))]);
    }

    /** A subscriber's, which ends at that instant. */
    public function until(DateTimeImmutable $end, string ...$topics): string
    {
        return $this->factory()->create([new Grant(['subscribe'], \array_values($topics))], ['exp' => $end]);
    }

    private function factory(): TokenFactoryInterface
    {
        return $this->hubs->getHub()->getFactory()
            ?? throw new LogicException('The hub of the test environment signs its tokens.');
    }
}
