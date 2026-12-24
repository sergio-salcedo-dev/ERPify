<?php

declare(strict_types=1);

namespace Erpify\Tests\Support\OpenApi;

use Erpify\Tests\Support\Dig;

/**
 * Builds a payload from a schema of the committed document, so a test can hand it to the denormalizer.
 *
 * @internal contract-generator support
 */
final readonly class PayloadSample
{
    public function __construct(private CommittedDocument $document)
    {
    }

    /**
     * A payload carrying every member the schema names, each with a value of its declared type.
     *
     * @param array<array-key, mixed> $schema
     */
    public function of(array $schema): mixed
    {
        $schema = $this->document->resolve($schema);
        $enum = $schema['enum'] ?? null;
        $anyOf = $schema['anyOf'] ?? null;

        if (\is_array($enum)) {
            return \array_first($enum);
        }

        if (\is_array($anyOf)) {
            return $this->of(Dig::array(\array_first($anyOf)));
        }

        $type = $schema['type'] ?? null;

        return match (\is_array($type) ? \array_first($type) : $type) {
            'object' => \array_map(
                fn (mixed $member): mixed => $this->of(Dig::array($member)),
                \is_array($schema['properties'] ?? null) ? $schema['properties'] : [],
            ),
            'array' => [$this->of(\is_array($schema['items'] ?? null) ? $schema['items'] : ['type' => 'string'])],
            'integer' => \max(1, \is_int($schema['minimum'] ?? null) ? $schema['minimum'] : 1),
            'number' => 1.5,
            'boolean' => true,
            default => $this->text($schema),
        };
    }

    /**
     * @param array<array-key, mixed> $schema
     */
    private function text(array $schema): string
    {
        return match ($schema['format'] ?? null) {
            'uuid' => '0190a8f3-5b7a-7c1e-9d2f-3a4b5c6d7e8f',
            'email' => 'someone@example.test',
            'date-time' => '2099-06-15T12:00:00+00:00',
            default => \str_repeat('x', \max(1, \is_int($schema['minLength'] ?? null) ? $schema['minLength'] : 1)),
        };
    }
}
