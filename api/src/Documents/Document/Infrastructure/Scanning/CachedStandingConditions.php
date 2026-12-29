<?php

declare(strict_types=1);

namespace Erpify\Documents\Document\Infrastructure\Scanning;

use DateTimeImmutable;
use Erpify\Documents\Document\Domain\Scanning\ScannerCondition;
use Erpify\Documents\Document\Domain\Scanning\StandingCondition;
use Erpify\Documents\Document\Domain\Scanning\StandingConditions;
use Override;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;

/**
 * Kept in PostgreSQL (`cache.documents_scanner_conditions`): two workers run the scan sweep, and each is recreated by
 * a deploy, so a condition held in memory or in a container's own files would start again with every one of them.
 *
 * An entry is two dates and never an object, so a release that changes the class still reads what the one before
 * it stored.
 */
#[AsAlias(StandingConditions::class)]
final readonly class CachedStandingConditions implements StandingConditions
{
    public function __construct(
        #[Autowire(service: 'cache.documents_scanner_conditions')]
        private CacheInterface $pool,
    ) {
    }

    #[Override]
    public function find(ScannerCondition $condition): ?StandingCondition
    {
        $stored = $this->stored($condition);
        $since = \is_array($stored) ? self::instant($stored['since'] ?? null) : null;

        return $since instanceof DateTimeImmutable
            ? new StandingCondition($since, self::instant($stored['reportedAt'] ?? null))
            : null;
    }

    #[Override]
    public function keep(ScannerCondition $condition, StandingCondition $standing): void
    {
        // INF recomputes, which replaces what the pool holds.
        $this->pool->get($condition->value, static fn (): array => [
            'since' => $standing->since->format(DATE_ATOM),
            'reportedAt' => $standing->reportedAt?->format(DATE_ATOM),
        ], INF);
    }

    #[Override]
    public function forget(ScannerCondition $condition): void
    {
        $this->pool->delete($condition->value);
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
