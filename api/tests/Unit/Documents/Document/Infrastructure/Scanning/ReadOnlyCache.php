<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Documents\Document\Infrastructure\Scanning;

use Override;
use Symfony\Component\Cache\CacheItem;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;

/**
 * A pool whose store answers reads and, while `$refuses`, takes no write: a value is computed and lost, a deletion is
 * answered false, and neither throws.
 *
 * @internal
 */
final class ReadOnlyCache implements CacheInterface
{
    public bool $refuses = true;

    /**
     * @param array<string, mixed> $values
     */
    public function __construct(private array $values = [])
    {
    }

    /**
     * @param array<string, bool>|null $metadata
     *
     * @param-out array<string, bool> $metadata
     */
    #[Override]
    public function get(string $key, callable $callback, ?float $beta = null, ?array &$metadata = null): mixed
    {
        $metadata = [];
        $save = true;

        // A plain read stores nothing of what it misses: the adapter's own reads refuse to.
        if (INF !== $beta) {
            return $this->values[$key] ?? $callback(new CacheItem(), $save);
        }

        $value = $callback(new CacheItem(), $save);

        if ($this->refuses) {
            $metadata[ItemInterface::METADATA_SAVE_FAILED] = true;

            return $value;
        }

        return $this->values[$key] = $value;
    }

    #[Override]
    public function delete(string $key): bool
    {
        if ($this->refuses) {
            return false;
        }

        unset($this->values[$key]);

        return true;
    }
}
