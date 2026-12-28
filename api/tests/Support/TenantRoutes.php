<?php

declare(strict_types=1);

namespace Erpify\Tests\Support;

use Erpify\Tests\Support\OpenApi\CommittedDocument;
use Erpify\Tests\Support\OpenApi\UntypedOperations;

/**
 * Every route of `api/.route-manifest.json`, described from `api/openapi.json` and
 * `api/.public-access-exemptions`. None of the three is a list this class keeps, so a route added to the
 * application is in the universe without anybody remembering it.
 *
 * @internal test support
 */
final class TenantRoutes
{
    private const string PARAMETER = '/\{(\w+)\}/';

    /**
     * @return array<string, TenantRoute> by name
     */
    public static function inManifest(string $apiRoot): array
    {
        $document = CommittedDocument::atApiRoot($apiRoot);
        $operations = $document->operations();
        $untyped = UntypedOperations::fromFile($apiRoot . '/.openapi-untyped-operations');
        $public = \array_keys(PublicAccessExemptionRegistry::parse(
            AllowlistFile::entries($apiRoot . '/.public-access-exemptions'),
        ));
        $routes = [];

        foreach (self::manifest($apiRoot) as $name => $entry) {
            $path = Dig::string($entry, 'path');
            $operation = $operations[$name]['operation'] ?? [];
            \preg_match_all(self::PARAMETER, $path, $parameters);

            $routes[$name] = self::describe(
                $name,
                $parameters[1],
                $document,
                $operation,
                isset($untyped->of($name)['request']) || !isset($operations[$name]),
                \array_any($public, static fn (string $pattern): bool => 1 === \preg_match(
                    \sprintf('#%s#', $pattern),
                    $path,
                )),
            );
        }

        return $routes;
    }

    /**
     * @return array<string, mixed>
     */
    public static function manifest(string $apiRoot): array
    {
        $manifest = [];
        $raw = (string) \file_get_contents($apiRoot . '/.route-manifest.json');

        foreach (Dig::array(\json_decode($raw, true, flags: JSON_THROW_ON_ERROR)) as $name => $entry) {
            $manifest[(string) $name] = $entry;
        }

        return $manifest;
    }

    /**
     * @param list<string>            $pathParameters
     * @param array<array-key, mixed> $operation
     *
     * @SuppressWarnings("PHPMD.BooleanArgumentFlag") both flags are facts of the route, stored as they arrive
     */
    public static function describe(
        string $name,
        array $pathParameters,
        CommittedDocument $document,
        array $operation,
        bool $hasUndocumentedBody = false,
        bool $isPublic = false,
    ): TenantRoute {
        $body = self::propertiesOf($document, self::jsonSchema($operation['requestBody'] ?? null));
        $answer = $operation['responses'] ?? [];

        return new TenantRoute(
            $name,
            $pathParameters,
            \array_keys($body),
            \array_keys(\array_filter($body, static fn (array $schema): bool => self::namesARow($document, $schema))),
            self::uuidQueryParameters($document, $operation['parameters'] ?? null),
            \is_array($answer) && isset(self::propertiesOf(
                $document,
                self::jsonSchema($answer['200'] ?? null),
            )['pagination']),
            $hasUndocumentedBody,
            $isPublic,
        );
    }

    /**
     * @return list<string>
     */
    private static function uuidQueryParameters(CommittedDocument $document, mixed $parameters): array
    {
        $names = [];

        foreach (\is_array($parameters) ? $parameters : [] as $parameter) {
            $parameter = \is_array($parameter) ? $document->resolve($parameter) : [];
            $schema = \is_array($parameter['schema'] ?? null) ? $parameter['schema'] : [];

            if ('query' === ($parameter['in'] ?? null) && self::namesARow($document, $schema)) {
                $names[] = Dig::string($parameter, 'name');
            }
        }

        return $names;
    }

    /**
     * The properties of a schema by dotted name, so an id nested in an object or a list is not missed.
     *
     * @param array<array-key, mixed> $schema
     *
     * @return array<string, array<array-key, mixed>>
     */
    private static function propertiesOf(CommittedDocument $document, array $schema, string $under = ''): array
    {
        $schema = $document->resolve($schema);
        $properties = [];

        foreach (self::children($schema) as $child) {
            $properties += self::propertiesOf($document, $child, $under);
        }

        foreach (\is_array($schema['properties'] ?? null) ? $schema['properties'] : [] as $name => $property) {
            $dotted = $under . $name;
            $property = \is_array($property) ? $property : [];
            $properties[$dotted] = $document->resolve($property);
            // The contract nests nothing recursive in a payload; the bound keeps a schema that did from looping.
            $properties += \substr_count($dotted, '.') < 5
                ? self::propertiesOf($document, $property, $dotted . '.')
                : [];
        }

        return $properties;
    }

    /**
     * @param array<array-key, mixed> $schema
     *
     * @return list<array<array-key, mixed>>
     */
    private static function children(array $schema): array
    {
        $children = [$schema['items'] ?? null];

        foreach (['allOf', 'anyOf', 'oneOf'] as $composition) {
            \array_push($children, ...\is_array($schema[$composition] ?? null) ? $schema[$composition] : []);
        }

        return \array_values(\array_filter($children, \is_array(...)));
    }

    /**
     * @param array<array-key, mixed> $schema
     */
    private static function namesARow(CommittedDocument $document, array $schema): bool
    {
        $schema = $document->resolve($schema);

        return 'uuid' === ($schema['format'] ?? null) || \array_any(
            self::children($schema),
            static fn (array $child): bool => self::namesARow($document, $child),
        );
    }

    /**
     * @return array<array-key, mixed>
     */
    private static function jsonSchema(mixed $message): array
    {
        foreach (['content', 'application/json', 'schema'] as $member) {
            $message = \is_array($message) ? $message[$member] ?? null : null;
        }

        return \is_array($message) ? $message : [];
    }
}
