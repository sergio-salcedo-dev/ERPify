<?php

declare(strict_types=1);

namespace Erpify\Tests\Support\OpenApi;

use Erpify\Tests\Support\Dig;
use JsonSchema\Constraints\Factory;
use JsonSchema\SchemaStorage;
use JsonSchema\Validator;
use UnexpectedValueException;

/**
 * An OpenAPI document — the committed `api/openapi.json`, as a rule — read as data by the tests that hold it
 * to something else.
 *
 * @internal contract-generator support
 */
final readonly class CommittedDocument
{
    private const string REF_PREFIX = '#/components/schemas/';

    private const string URI = 'file://openapi.json';

    /**
     * @param array<array-key, mixed> $document
     */
    private function __construct(private array $document, public string $json)
    {
    }

    public static function atApiRoot(string $apiRoot): self
    {
        $json = \file_get_contents($apiRoot . '/openapi.json');

        if (false === $json) {
            throw new UnexpectedValueException('api/openapi.json is missing. Run `make sf.openapi`.');
        }

        return new self(Dig::array(\json_decode($json, true, 512, JSON_THROW_ON_ERROR)), $json);
    }

    /**
     * A document held in memory, for a test that builds one instead of reading the committed file.
     *
     * @param array<array-key, mixed> $document
     */
    public static function of(array $document): self
    {
        $json = \json_encode($document, JSON_THROW_ON_ERROR);

        return new self(Dig::array(\json_decode($json, true, 512, JSON_THROW_ON_ERROR)), $json);
    }

    /**
     * @return array<string, array{verb: string, path: string, operation: array<array-key, mixed>}> by operation id
     */
    public function operations(): array
    {
        $operations = [];

        foreach (Dig::array($this->document, 'paths') as $path => $verbs) {
            foreach (Dig::array($verbs) as $verb => $operation) {
                $id = Dig::string($operation, 'operationId');

                if (isset($operations[$id])) {
                    throw new UnexpectedValueException(\sprintf('Two operations share the id "%s".', $id));
                }

                $operations[$id] = [
                    'verb' => (string) $verb,
                    'path' => (string) $path,
                    'operation' => Dig::array($operation),
                ];
            }
        }

        return $operations;
    }

    /**
     * @return array<array-key, mixed>
     */
    public function schema(string $name): array
    {
        return Dig::array($this->document, 'components', 'schemas', $name);
    }

    /**
     * What a JSON Schema validator objects to when `$value` is read as the named component.
     *
     * @param array<array-key, mixed> $value
     *
     * @return array<array-key, mixed> empty when the value conforms
     */
    public function violationsOf(array $value, string $schemaName): array
    {
        return $this->validate($value, self::REF_PREFIX . $schemaName);
    }

    /**
     * What a validator objects to when `$body` is read as the JSON an operation answers one status with.
     *
     * @param array<array-key, mixed> $body
     *
     * @return array<array-key, mixed> empty when the body conforms
     */
    public function responseViolationsOf(string $operationId, int $status, array $body): array
    {
        $operation = $this->operations()[$operationId] ?? throw new UnexpectedValueException(
            \sprintf('The document has no operation "%s".', $operationId),
        );
        // Fails here, by name, when the operation does not state that status with a JSON body.
        Dig::array($operation['operation'], 'responses', (string) $status, 'content', 'application/json', 'schema');

        return $this->validate($body, \sprintf(
            '#/paths/%s/%s/responses/%d/content/application~1json/schema',
            \str_replace(['~', '/'], ['~0', '~1'], $operation['path']),
            $operation['verb'],
            $status,
        ));
    }

    /**
     * @return array<string, array<array-key, mixed>> the schema of each `in: query` parameter, by name
     */
    public function queryParametersOf(string $operationId): array
    {
        $schemas = [];

        foreach (Dig::array($this->operations()[$operationId]['operation'] ?? [], 'parameters') as $parameter) {
            if ('query' === Dig::string($parameter, 'in')) {
                $schemas[Dig::string($parameter, 'name')] = Dig::array($parameter, 'schema');
            }
        }

        return $schemas;
    }

    /**
     * @return list<string> the ids of the operations that take at least one query parameter
     */
    public function operationsWithAQuery(): array
    {
        return \array_values(\array_filter(
            \array_keys($this->operations()),
            fn (string $id): bool => isset($this->operations()[$id]['operation']['parameters'])
                && [] !== $this->queryParametersOf($id),
        ));
    }

    /**
     * @param array<array-key, mixed> $value
     *
     * @return array<array-key, mixed>
     */
    private function validate(array $value, string $pointer): array
    {
        $schemaStorage = new SchemaStorage();
        $schemaStorage->addSchema(
            self::URI,
            (object) (array) \json_decode($this->json, false, 512, JSON_THROW_ON_ERROR),
        );
        $validator = new Validator(new Factory($schemaStorage));
        $data = \json_decode(\json_encode($value, JSON_THROW_ON_ERROR), false, 512, JSON_THROW_ON_ERROR);
        $validator->validate($data, (object) ['$ref' => self::URI . $pointer]);

        return $validator->getErrors();
    }

    /**
     * The schema a `$ref` node points at, or the node itself when it is not a reference.
     *
     * @param array<array-key, mixed> $node
     *
     * @return array<array-key, mixed>
     */
    public function resolve(array $node): array
    {
        $name = self::referencedName($node);

        return null === $name ? $node : $this->schema($name);
    }

    /**
     * The object schemas reachable from one member (`responses` / `requestBody`) of every operation, nested
     * references included.
     *
     * @return list<string> component names
     */
    public function objectSchemasReachableFrom(string $member): array
    {
        $pending = [];

        foreach ($this->operations() as $entry) {
            $pending[] = $entry['operation'][$member] ?? [];
        }

        $names = [];

        while ([] !== $pending) {
            $node = \array_pop($pending);

            if (!\is_array($node)) {
                continue;
            }

            $name = self::referencedName($node);

            if (null === $name) {
                \array_push($pending, ...\array_values($node));
            } elseif (!isset($names[$name])) {
                $names[$name] = true;
                $pending[] = $this->schema($name);
            }
        }

        return \array_values(\array_filter(
            \array_keys($names),
            fn (string $name): bool => 'object' === ($this->schema($name)['type'] ?? null),
        ));
    }

    /**
     * @param array<array-key, mixed> $node
     */
    private static function referencedName(array $node): ?string
    {
        $ref = $node['$ref'] ?? null;

        return \is_string($ref) && \str_starts_with($ref, self::REF_PREFIX)
            ? \substr($ref, \strlen(self::REF_PREFIX))
            : null;
    }
}
