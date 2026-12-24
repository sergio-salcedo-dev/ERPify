<?php

declare(strict_types=1);

namespace Erpify\Shared\Correlation\Infrastructure;

use Erpify\Shared\Correlation\Application\CorrelationContext;
use Erpify\Shared\Http\Infrastructure\CorrelationIdListener;
use Erpify\Shared\Uuid\Domain\Uuid;
use Override;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Contracts\Service\ResetInterface;

/**
 * {@link CorrelationContext} over the three scopes a process can be in, read in this order:
 *
 *  - **a delivery** — a worker is handling a message; the id is the one the message carried, or a fresh
 *    one when it carried none (a scheduler tick, a message queued by a release that did not stamp);
 *  - **a request** — the id {@see CorrelationIdListener} minted onto the MAIN request, so a sub-request
 *    answers with its parent's id rather than minting a second one for the same user action;
 *  - **the process** — neither is in flight (a console command, a worker between messages); an id is
 *    minted on first use and kept, so what one command writes correlates among itself.
 *
 * The request scope holds no state here — it lives and dies with the request object. The other two do,
 * and both processes that outlive a unit of work clear them: the kernel resets services before each
 * request it serves in worker mode, and the consumer resets them after each message, on top of the
 * explicit {@see leaveDelivery()} its listener calls.
 *
 * A carried id is held to the canonical shape before it is adopted. It was minted here and has only been
 * through this application's own queue table, so the check is not a trust decision about a caller; it
 * keeps a row edited by hand from choosing how the audit trail groups.
 */
#[AsAlias(CorrelationContext::class)]
final class ScopedCorrelationContext implements CorrelationContext, ResetInterface
{
    private ?string $delivery = null;

    private ?string $process = null;

    public function __construct(private readonly RequestStack $requestStack)
    {
    }

    #[Override]
    public function current(): string
    {
        return $this->delivery ?? $this->ofMainRequest() ?? $this->ofProcess();
    }

    public function enterDelivery(?string $carried): void
    {
        $this->delivery = null !== $carried && CorrelationIdListener::isCanonical($carried)
            ? $carried
            : Uuid::generate();
    }

    public function leaveDelivery(): void
    {
        $this->delivery = null;
    }

    #[Override]
    public function reset(): void
    {
        $this->delivery = null;
        $this->process = null;
    }

    private function ofProcess(): string
    {
        return $this->process ??= Uuid::generate();
    }

    private function ofMainRequest(): ?string
    {
        $stored = $this->requestStack->getMainRequest()?->attributes->get(CorrelationIdListener::ATTRIBUTE_KEY);

        return \is_string($stored) && CorrelationIdListener::isCanonical($stored) ? $stored : null;
    }
}
