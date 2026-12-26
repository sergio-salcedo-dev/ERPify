<?php

declare(strict_types=1);

namespace Erpify\Tests\Support\OpenApi;

use Erpify\Shared\Http\Infrastructure\StrictRequestPayload;
use ReflectionAttribute;
use ReflectionMethod;
use ReflectionNamedType;
use ReflectionParameter;
use Symfony\Component\HttpKernel\Attribute\MapQueryString;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Throwable;

/**
 * Reads the request and response contract of one controller action off the code that implements it.
 *
 * The request half is reflection, done here: the parameter carrying `#[MapRequestPayload]` (or a subclass)
 * names the body DTO, those carrying `#[MapQueryString]` name the query DTOs, and a scalar parameter named
 * like a path placeholder gives that placeholder its type. The response half cannot be reflection, because
 * every action returns `Response`; {@see ResponseReader} reads it from the action's syntax tree.
 *
 * A facet that cannot be read is reported with its reason rather than approximated.
 *
 * @internal contract-generator support
 */
final readonly class OperationReader
{
    private const array BODY_METHODS = ['POST', 'PUT', 'PATCH'];

    private const array SCALAR_SCHEMA_TYPES = [
        'int' => 'integer',
        'string' => 'string',
        'float' => 'number',
        'bool' => 'boolean',
    ];

    public function __construct(private ResponseReader $responseReader = new ResponseReader())
    {
    }

    /**
     * @param class-string $controller
     * @param string       $httpMethod     the method the route admits
     * @param list<string> $pathParameters the placeholder names of the route path
     */
    public function read(string $controller, string $action, string $httpMethod, array $pathParameters): OperationShape
    {
        $method = new ReflectionMethod($controller, $action);
        $underivable = [];
        $body = \array_first($this->mapped($method, MapRequestPayload::class));

        if (!$body instanceof ReflectionParameter && \in_array($httpMethod, self::BODY_METHODS, true)) {
            // Not even an action without a `Request` parameter proves the body is unread: the firewall
            // consumes the sign-in body before any action runs.
            $underivable[OperationShape::REQUEST] = 'the method carries a body and the action maps no payload DTO';
        }

        try {
            $responses = $this->responseReader->responses($method);
        } catch (Throwable $throwable) {
            // Syntax the reader was never taught is a refusal with a reason too, not a crash with a stack.
            $responses = [];
            $underivable[OperationShape::RESPONSE] = $throwable instanceof ContractDerivationFailed
                ? $throwable->getMessage()
                : 'the reader could not follow the action: ' . $throwable->getMessage();
        }

        return new OperationShape(
            self::classOf($body),
            $body instanceof ReflectionParameter && self::isStrict($body),
            \array_values(\array_filter(\array_map(
                self::classOf(...),
                $this->mapped($method, MapQueryString::class),
            ))),
            $this->pathTypes($method, $pathParameters),
            $responses,
            $underivable,
        );
    }

    /**
     * The parameters the framework maps a DTO into for one attribute family, subclasses included.
     *
     * @param class-string $attribute
     *
     * @return list<ReflectionParameter>
     */
    private function mapped(ReflectionMethod $method, string $attribute): array
    {
        $mapped = [];

        foreach ($method->getParameters() as $parameter) {
            if (
                [] !== $parameter->getAttributes($attribute, ReflectionAttribute::IS_INSTANCEOF)
                && null !== self::classOf($parameter)
            ) {
                $mapped[] = $parameter;
            }
        }

        return $mapped;
    }

    /**
     * @return class-string|null
     */
    private static function classOf(?ReflectionParameter $parameter): ?string
    {
        $type = $parameter?->getType();
        $name = $type instanceof ReflectionNamedType ? $type->getName() : '';

        return \class_exists($name) ? $name : null;
    }

    private static function isStrict(ReflectionParameter $body): bool
    {
        $attribute = \array_first($body->getAttributes(MapRequestPayload::class, ReflectionAttribute::IS_INSTANCEOF));

        return $attribute?->newInstance() instanceof StrictRequestPayload;
    }

    /**
     * @param list<string> $pathParameters
     *
     * @return array<string, string> placeholder → JSON Schema type
     */
    private function pathTypes(ReflectionMethod $method, array $pathParameters): array
    {
        $types = [];

        foreach ($method->getParameters() as $parameter) {
            $type = $parameter->getType();
            $typeName = $type instanceof ReflectionNamedType ? $type->getName() : '';
            $schemaType = self::SCALAR_SCHEMA_TYPES[$typeName] ?? null;

            if (null !== $schemaType && \in_array($parameter->getName(), $pathParameters, true)) {
                $types[$parameter->getName()] = $schemaType;
            }
        }

        return $types;
    }
}
