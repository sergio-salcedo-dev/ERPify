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
        return $this->sample($schema, false);
    }

    /**
     * The smallest payload the schema admits: only the members it requires, at every depth, or the first ones
     * when it requires a number of them and none by name.
     *
     * @param array<array-key, mixed> $schema
     */
    public function ofRequiredOnly(array $schema): mixed
    {
        return $this->sample($schema, true);
    }

    /**
     * @param array<array-key, mixed> $schema
     */
    private function sample(array $schema, bool $requiredOnly): mixed
    {
        // Read before the reference is followed: a closed set beside a `$ref` narrows what it points at.
        $enum = $schema['enum'] ?? null;
        $schema = $this->document->resolve($schema);
        $enum ??= $schema['enum'] ?? null;
        $anyOf = $schema['anyOf'] ?? null;

        if (\is_array($enum)) {
            return \array_first($enum);
        }

        if (\is_array($anyOf)) {
            return $this->sample(Dig::array(\array_first($anyOf)), $requiredOnly);
        }

        $type = $schema['type'] ?? null;
        $items = \is_array($schema['items'] ?? null) ? $schema['items'] : ['type' => 'string'];

        return match (\is_array($type) ? \array_first($type) : $type) {
            'object' => \array_map(
                fn (mixed $member): mixed => $this->sample(Dig::array($member), $requiredOnly),
                self::members($schema, $requiredOnly),
            ),
            'array' => [$this->sample($items, $requiredOnly)],
            'integer' => \max(1, \is_int($schema['minimum'] ?? null) ? $schema['minimum'] : 1),
            'number' => 1.5,
            'boolean' => true,
            default => $this->text($schema),
        };
    }

    /**
     * @param array<array-key, mixed> $schema
     *
     * @return array<array-key, mixed> the property schemas to fill, by member name
     */
    private static function members(array $schema, bool $requiredOnly): array
    {
        $properties = \is_array($schema['properties'] ?? null) ? $schema['properties'] : [];
        $required = \is_array($schema['required'] ?? null) ? $schema['required'] : [];

        if (!$requiredOnly) {
            return $properties;
        }

        return [] === $required && \is_int($schema['minProperties'] ?? null)
            ? \array_slice($properties, 0, $schema['minProperties'], true)
            : \array_filter(
                $properties,
                static fn (int|string $name): bool => \in_array($name, $required, true),
                ARRAY_FILTER_USE_KEY,
            );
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
