<?php

declare(strict_types=1);

namespace Erpify\Shared\Audit\Infrastructure;

use Erpify\Shared\Audit\Application\ActorContextFactory;
use Erpify\Shared\Audit\Application\AuditEntryFactory;
use Erpify\Shared\Audit\Application\AuditLogEntry;
use Erpify\Shared\Audit\Domain\AuditLevel;
use Erpify\Shared\Audit\Domain\AuditProvenance;
use Erpify\Shared\Audit\Domain\AuditResource;
use Erpify\Shared\Clock\Domain\Clock;
use Erpify\Shared\Correlation\Application\CorrelationContext;
use Erpify\Shared\Uuid\Domain\Uuid;
use Override;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Production {@see AuditEntryFactory}: seals the trusted context onto each entry inside the request
 * cycle. The actor comes from {@see ActorContextFactory}, the instant from {@see Clock} and the
 * correlation id from {@see CorrelationContext} — the request's when one is in flight, the id a message
 * carried when a worker is handling it, the process's otherwise — so the
 * rows one unit of work writes share theirs, and the only entry without one is erasure evidence, from which
 * {@see AuditLogEntry::create()} removes it. The client `ip` and `user_agent` are
 * read from the same in-flight request — `ip` via `Request::getClientIp()`, the exact trust-boundary decision the
 * rate-limiter already makes (honours `SYMFONY_TRUSTED_PROXIES`, which prod leaves empty, so the value is
 * the TCP peer unless a deployment names a load balancer there) — and are null off-request; both stay
 * tainted downstream.
 *
 * Sealing here — in the request cycle, not in the off-request worker that persists the entry — is what
 * keeps an activity entry from being mislabelled as a system act.
 */
#[AsAlias(AuditEntryFactory::class)]
final readonly class SealedAuditEntryFactory implements AuditEntryFactory
{
    /**
     * Mirrors the `VARCHAR(512)` width of the `user_agent` column, so an over-long (attacker-controlled)
     * header is trimmed to fit here rather than failing the INSERT — which on the synchronous `security`
     * path would turn a denial into a 5xx.
     */
    private const int MAX_USER_AGENT_LENGTH = 512;

    public function __construct(
        private ActorContextFactory $actorContextFactory,
        private Clock $clock,
        private RequestStack $requestStack,
        private CorrelationContext $correlation,
    ) {
    }

    #[Override]
    public function create(
        string $action,
        AuditLevel $level,
        ?AuditResource $resource = null,
        array $metadata = [],
        ?string $encryptionScopeId = null,
        ?string $id = null,
    ): AuditLogEntry {
        return AuditLogEntry::create(
            $action,
            $level,
            new AuditProvenance(
                $this->actorContextFactory->current(),
                $this->correlation->current(),
                $this->clock->now(),
                $this->resolveClientIp(),
                $this->resolveUserAgent(),
            ),
            $resource,
            $metadata,
            $encryptionScopeId,
            $id,
        );
    }

    #[Override]
    public function mintId(): string
    {
        return Uuid::generate();
    }

    private function resolveClientIp(): ?string
    {
        return $this->requestStack->getCurrentRequest()?->getClientIp();
    }

    /**
     * `mb_substr` is load-bearing beyond the length it names, and the second property is the fragile one:
     * a `User-Agent` carrying invalid UTF-8 reaches PHP intact (measured: bytes `41fffe42`), and this call
     * substitutes the bad ones on its way through (`413f3f42`) because it decodes rather than counts bytes.
     * Swapping it for `substr()` — which the length argument alone would justify — puts raw invalid UTF-8 into
     * a `jsonb`-adjacent column and **turns nothing red**, because no test asserts the encoding of a value the
     * suite never supplies. The truncation is the stated reason; the sanitisation is the accidental one, and
     * it is written here because it was measured once and would otherwise be rediscovered by an incident.
     */
    private function resolveUserAgent(): ?string
    {
        $userAgent = $this->requestStack->getCurrentRequest()?->headers->get('User-Agent');

        return null === $userAgent ? null : \mb_substr($userAgent, 0, self::MAX_USER_AGENT_LENGTH);
    }
}
