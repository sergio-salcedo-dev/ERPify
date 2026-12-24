<?php

declare(strict_types=1);

namespace Erpify\Tests\Support\OpenApi;

use Erpify\Tests\Support\AllowlistFile;

/**
 * The registry of operation facets the generator could not derive, each with the reason a person gave.
 *
 * A line is `<route-name> :: <request|response> :: <reason>`. It is an answer to a refusal, never a way to
 * silence one: {@see OpenApiGenerator} stops on an underivable facet with no line, and on a line whose facet
 * it can derive after all, so the file can shrink but cannot grow unnoticed nor go stale.
 *
 * @internal contract-generator support
 */
final readonly class UntypedOperations
{
    private const array FACETS = [OperationShape::REQUEST, OperationShape::RESPONSE];

    /**
     * @param array<string, array<string, string>> $reasons route name → facet → reason
     */
    private function __construct(private array $reasons)
    {
    }

    public static function fromFile(string $path): self
    {
        return self::fromLines(AllowlistFile::entries($path));
    }

    /**
     * @param list<string> $lines registry lines, comments and blanks already dropped
     */
    public static function fromLines(array $lines): self
    {
        $reasons = [];

        foreach ($lines as $line) {
            $fields = \array_map(\trim(...), \explode('::', $line));

            if (
                3 !== \count($fields)
                || '' === $fields[0]
                || '' === $fields[2]
                || !\in_array($fields[1], self::FACETS, true)
            ) {
                throw new ContractDerivationFailed(
                    \sprintf('"%s" is not `<route-name> :: <request|response> :: <reason>`', $line),
                );
            }

            if (isset($reasons[$fields[0]][$fields[1]])) {
                throw new ContractDerivationFailed(\sprintf('"%s :: %s" is registered twice', $fields[0], $fields[1]));
            }

            $reasons[$fields[0]][$fields[1]] = $fields[2];
        }

        return new self($reasons);
    }

    public static function none(): self
    {
        return new self([]);
    }

    /**
     * @return array<string, string> facet → reason
     */
    public function of(string $routeName): array
    {
        return $this->reasons[$routeName] ?? [];
    }

    /**
     * @return list<string> registered route names
     */
    public function routeNames(): array
    {
        return \array_keys($this->reasons);
    }
}
