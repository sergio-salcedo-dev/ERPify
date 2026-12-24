<?php

declare(strict_types=1);

namespace Erpify\Tests\Support\OpenApi;

/**
 * Assembles the OpenAPI document of the API from the routes the router declares and the contract each
 * action's code states.
 *
 * Every route becomes one operation per method it admits, named after the route. Three shapes are stated
 * here once because no DTO carries them: the `data` envelope the responders wrap a resource in, the
 * `pagination` member a search adds beside it, and the RFC 9457 problem every operation answers a refusal
 * with. {@see \Erpify\Tests\Functional\Shared\OpenApi\DocumentedSchemaConformanceTest} holds the last two to what the
 * code emits.
 *
 * An operation whose request or response the reader could not derive is still listed — with its path and
 * verb, an `x-untyped` member naming the facet and the registered reason, and for a response a `2XX` entry
 * that promises nothing about the body.
 *
 * @internal contract-generator support
 */
final readonly class OpenApiGenerator
{
    public const string UNTYPED = 'x-untyped';

    private const string JSON = 'application/json';

    public function __construct(
        private OperationReader $reader = new OperationReader(),
    ) {
    }

    /**
     * @param list<RoutedAction> $actions
     *
     * @return array<string, mixed>
     */
    public function generate(array $actions, UntypedOperations $untyped): array
    {
        $schemas = new SchemaFactory();
        $paths = [];
        $complaints = $this->unknownRegistrations($actions, $untyped);

        foreach ($actions as $action) {
            $shape = $this->reader->read(
                $action->controller,
                $action->action,
                $action->methods,
                $action->pathParameters(),
            );
            $registered = $untyped->of($action->name);
            $complaints = [...$complaints, ...$this->disagreements($action, $shape, $registered)];

            foreach ($action->methods as $method) {
                $paths[$action->path][\strtolower($method)] = $this->operation(
                    $action,
                    $shape,
                    $registered,
                    $schemas,
                    \count($action->methods) > 1 ? $method : null,
                );
            }
        }

        if ([] !== $complaints) {
            throw new ContractDerivationFailed(\implode("\n", $complaints));
        }

        \ksort($paths);

        return [
            'openapi' => '3.1.0',
            'info' => ['title' => 'ERPify API', 'version' => 'v1'],
            'paths' => \array_map(self::sortedByKey(...), $paths),
            'components' => [
                'schemas' => self::sortedByKey($schemas->components() + SharedSchemas::all()),
                'responses' => ['Problem' => SharedSchemas::problemResponse()],
            ],
        ];
    }

    /**
     * @param list<RoutedAction> $actions
     *
     * @return list<string>
     */
    private function unknownRegistrations(array $actions, UntypedOperations $untyped): array
    {
        $names = \array_map(static fn (RoutedAction $action): string => $action->name, $actions);

        return \array_map(
            static fn (string $name): string => \sprintf(
                '%s: registered as untyped, but the router declares no such route — delete the line.',
                $name,
            ),
            \array_values(\array_diff($untyped->routeNames(), $names)),
        );
    }

    /**
     * @param array<string, string> $registered
     *
     * @return list<string>
     */
    private function disagreements(RoutedAction $action, OperationShape $shape, array $registered): array
    {
        $complaints = [];

        foreach (\array_diff_key($shape->underivable, $registered) as $facet => $why) {
            $complaints[] = \sprintf(
                '%s: the %s cannot be derived (%s). Make the action state it through a DTO,'
                . ' or register `%s :: %s :: <reason>`.',
                $action->name,
                $facet,
                $why,
                $action->name,
                $facet,
            );
        }

        foreach (\array_keys(\array_diff_key($registered, $shape->underivable)) as $facet) {
            $complaints[] = \sprintf(
                '%s: the %s is registered as untyped but is derivable now — delete the line.',
                $action->name,
                $facet,
            );
        }

        return $complaints;
    }

    /**
     * @param array<string, string> $registered
     *
     * @return array<string, mixed>
     */
    private function operation(
        RoutedAction $action,
        OperationShape $shape,
        array $registered,
        SchemaFactory $schemas,
        ?string $methodSuffix,
    ): array {
        $operation = [
            'operationId' => null === $methodSuffix ? $action->name : $action->name . '_' . \strtolower($methodSuffix),
        ];
        $parameters = [...$this->pathParameters($action, $shape), ...$this->queryParameters($shape, $schemas)];

        if ([] !== $parameters) {
            $operation['parameters'] = $parameters;
        }

        if (null !== $shape->body) {
            $operation['requestBody'] = [
                'required' => true,
                'content' => [
                    self::JSON => [
                        'schema' => $schemas->payload(
                            $shape->body,
                            $shape->strictBody ? SchemaMode::StrictPayload : SchemaMode::Payload,
                        ),
                    ],
                ],
            ];
        }

        $operation['responses'] = [];

        foreach ($shape->responses as $response) {
            $operation['responses'][(string) $response->status] = $this->response($response, $schemas);
        }

        if (isset($registered[OperationShape::RESPONSE])) {
            $operation['responses']['2XX'] = ['description' => 'Not typed: ' . $registered[OperationShape::RESPONSE]];
        }

        $operation['responses']['default'] = ['$ref' => '#/components/responses/Problem'];

        if ([] !== $registered) {
            \ksort($registered);
            $operation[self::UNTYPED] = $registered;
        }

        return $operation;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function pathParameters(RoutedAction $action, OperationShape $shape): array
    {
        return \array_map(
            static fn (string $name): array => [
                'name' => $name,
                'in' => 'path',
                'required' => true,
                'schema' => ['type' => $shape->pathTypes[$name] ?? 'string'],
            ],
            $action->pathParameters(),
        );
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function queryParameters(OperationShape $shape, SchemaFactory $schemas): array
    {
        if (null === $shape->query) {
            return [];
        }

        return \array_map(
            static function (array $member): array {
                $parameter = [
                    'name' => $member['name'],
                    'in' => 'query',
                    'required' => $member['required'],
                    'schema' => $member['schema'],
                ];

                // PHP reads `filters[0][field]=…` into nested arrays; `deepObject` is the closest OpenAPI names it.
                return \in_array($member['schema']['type'] ?? null, ['array', 'object'], true)
                    ? $parameter + ['style' => 'deepObject', 'explode' => true]
                    : $parameter;
            },
            $schemas->members($shape->query),
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function response(ResponseShape $response, SchemaFactory $schemas): array
    {
        if ([] === $response->resources) {
            return ['description' => 'No body.'];
        }

        $alternatives = \array_map($schemas->response(...), $response->resources);
        $resource = 1 === \count($alternatives) ? $alternatives[0] : ['anyOf' => $alternatives];
        $envelope = match ($response->kind) {
            ResponseKind::Single => ['data' => $resource],
            ResponseKind::Collection => ['data' => ['type' => 'array', 'items' => $resource]],
            ResponseKind::Page => [
                'data' => ['type' => 'array', 'items' => $resource],
                'pagination' => ['$ref' => '#/components/schemas/' . SharedSchemas::PAGINATION],
            ],
            ResponseKind::Empty => throw new ContractDerivationFailed('an empty response names a resource'),
        };

        return [
            'description' => 'The resource, inside the `data` envelope.',
            'content' => [self::JSON => ['schema' => [
                'type' => 'object',
                'properties' => $envelope,
                'required' => \array_keys($envelope),
                'additionalProperties' => false,
            ]]],
        ];
    }

    /**
     * @param array<string, mixed> $map
     *
     * @return array<string, mixed>
     */
    private static function sortedByKey(array $map): array
    {
        \ksort($map);

        return $map;
    }
}
