<?php

declare(strict_types=1);

namespace Erpify\Documents\Document\Infrastructure\Scanning;

use DateTimeImmutable;
use Erpify\Documents\Document\Domain\Scanning\ScannerCondition;
use Erpify\Documents\Document\Domain\Scanning\StandingCondition;
use Erpify\Documents\Document\Domain\Scanning\StandingConditions;
use Override;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;

/**
 * Kept in PostgreSQL (`cache.documents_scanner_conditions`): two workers run the scan sweep, and each is recreated by
 * a deploy, so a condition held in memory or in a container's own files would start again with every one of them.
 *
 * An entry is dates and never an object, so a release that changes the class still reads what the one before
 * it stored.
 *
 * What the pool refuses to store or to drop is held here for the rest of this process, or the conditions would be lost
 * or reported at every pass. That is said once, until a write is taken again.
 */
#[AsAlias(StandingConditions::class)]
final class CachedStandingConditions implements StandingConditions
{
    /** @var array<string, StandingCondition|null> what the pool refused, by condition; null is one that ended */
    private array $refused = [];

    public function __construct(
        #[Autowire(service: 'cache.documents_scanner_conditions')]
        private readonly CacheInterface $pool,
        #[Autowire(service: 'monolog.logger.observability')]
        private readonly LoggerInterface $logger,
    ) {
    }

    #[Override]
    public function find(ScannerCondition $condition): ?StandingCondition
    {
        if (\array_key_exists($condition->value, $this->refused)) {
            return $this->refused[$condition->value];
        }

        $stored = $this->stored($condition);

        if (!\is_array($stored)) {
            return null;
        }

        $since = self::instant($stored['since'] ?? null);
        $seenAt = self::instant($stored['seenAt'] ?? null);

        return $since instanceof DateTimeImmutable && $seenAt instanceof DateTimeImmutable
            ? StandingCondition::restore($since, $seenAt, self::instant($stored['reportedAt'] ?? null))
            : null;
    }

    #[Override]
    public function keep(ScannerCondition $condition, StandingCondition $standing): void
    {
        $metadata = [];
        // INF recomputes, which replaces what the pool holds.
        $this->pool->get($condition->value, static fn (): array => [
            'since' => $standing->since->format(DATE_ATOM),
            'seenAt' => $standing->seenAt->format(DATE_ATOM),
            'reportedAt' => $standing->reportedAt?->format(DATE_ATOM),
        ], INF, $metadata);

        $this->settle($condition, $standing, !($metadata[ItemInterface::METADATA_SAVE_FAILED] ?? false));
    }

    #[Override]
    public function forget(ScannerCondition $condition): void
    {
        $this->settle($condition, null, $this->pool->delete($condition->value));
    }

    private function settle(ScannerCondition $condition, ?StandingCondition $standing, bool $taken): void
    {
        if ($taken) {
            unset($this->refused[$condition->value]);

            return;
        }

        if ([] === $this->refused) {
            $this->logger->error('What the scanner was last seen doing cannot be stored; this process remembers it.', [
                'condition' => $condition->value,
            ]);
        }

        $this->refused[$condition->value] = $standing;
    }

    /**
     * What an earlier pass, or an earlier release, left: nothing vouches for its shape.
     *
     * @SuppressWarnings("PHPMD.UnusedFormalParameter") the contract hands the item before the flag that refuses it
     */
    private function stored(ScannerCondition $condition): mixed
    {
        return $this->pool->get(
            $condition->value,
            static function (ItemInterface $item, bool &$save): null {
                $save = false;

                return null;
            },
        );
    }

    private static function instant(mixed $stored): ?DateTimeImmutable
    {
        $instant = \is_string($stored) ? DateTimeImmutable::createFromFormat(DATE_ATOM, $stored) : false;

        return false === $instant ? null : $instant;
    }
}
