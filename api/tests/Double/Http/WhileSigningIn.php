<?php

declare(strict_types=1);

namespace Erpify\Tests\Double\Http;

use Closure;
use Symfony\Component\Mailer\Event\MessageEvent;
use Symfony\Component\Security\Http\Event\LoginSuccessEvent;

/**
 * Does something once, in the middle of a request that ends signed in: as soon as the firewall matched what was
 * presented, or when the mail a replaced credential sends is on its way, which is after that change was committed. A
 * service of the test container, for the reason {@see WhenAdmitted} gives.
 */
final class WhileSigningIn
{
    /** Ahead of the second step, the first thing that reads the identity again. */
    public const int PRIORITY = 65;

    /** @var class-string|null */
    private ?string $moment = null;

    private ?Closure $meanwhile = null;

    public function __invoke(LoginSuccessEvent|MessageEvent $event): void
    {
        if ($event::class !== $this->moment || !$this->meanwhile instanceof Closure) {
            return;
        }

        $act = $this->meanwhile;
        $this->meanwhile = null;
        $act();
    }

    /**
     * @param class-string<LoginSuccessEvent|MessageEvent> $moment
     * @param Closure(): void                              $act
     */
    public function meanwhile(string $moment, Closure $act): void
    {
        $this->moment = $moment;
        $this->meanwhile = $act;
    }
}
