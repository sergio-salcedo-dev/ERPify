<?php

declare(strict_types=1);

namespace Erpify\Tests\Support;

use Erpify\Shared\Tenancy\Infrastructure\Registry\TenancyRegistry;
use RuntimeException;

/**
 * The one reader of `api/.tenant-bypass-allowlist`. A line without its reason is refused, and so is one that puts the
 * predicate off, by the words the tenancy registries refuse.
 *
 * @internal test support
 */
final class TenantBypassAllowlist
{
    private const string SWEEP = '::sweep connection';

    /**
     * @return array<string, string> the reason, by `<file>::<method>`
     */
    public static function methods(): array
    {
        return \array_filter(
            self::read(),
            static fn (string $exempt): bool => !\str_ends_with($exempt, self::SWEEP),
            ARRAY_FILTER_USE_KEY,
        );
    }

    /**
     * @return list<string> the files, by path under `src`, sorted
     */
    public static function holdersOfTheSweepConnection(): array
    {
        $files = [];

        foreach (\array_keys(self::read()) as $exempt) {
            if (\str_ends_with($exempt, self::SWEEP)) {
                $files[] = \substr($exempt, 0, -\strlen(self::SWEEP));
            }
        }

        \sort($files);

        return $files;
    }

    /**
     * @param list<string> $lines
     *
     * @return array<string, string> the reason, by what it exempts
     */
    public static function parse(array $lines): array
    {
        $reasons = [];

        foreach ($lines as $line) {
            $sides = \explode('=>', $line, 2);
            $reason = \trim($sides[1] ?? '');

            if ('' === $reason) {
                throw new RuntimeException('An exemption states its reason: ' . $line);
            }

            TenancyRegistry::ensureNothingIsPutOff($reason, $line);
            $reasons[\trim($sides[0])] = $reason;
        }

        return $reasons;
    }

    /**
     * @return array<string, string>
     */
    private static function read(): array
    {
        return self::parse(AllowlistFile::entries(RepositoryRoot::path() . '/api/.tenant-bypass-allowlist'));
    }
}
