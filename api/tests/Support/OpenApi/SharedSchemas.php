<?php

declare(strict_types=1);

namespace Erpify\Tests\Support\OpenApi;

/**
 * The component schemas no DTO property list carries, because the code that emits them builds an array by
 * hand: the cursor-only pagination envelope, the RFC 9457 problem document and one of its violations.
 *
 * Together with the `data` envelope {@see OpenApiGenerator} wraps a resource in, they are the only shapes in
 * the document written rather than derived. Functional tests validate against them what the real responders
 * and the real error pipeline answer.
 *
 * @internal contract-generator support
 */
final class SharedSchemas
{
    public const string PAGINATION = 'Pagination';

    public const string PROBLEM = 'ProblemDetails';

    public const string VIOLATION = 'ProblemViolation';

    /** Component names no DTO may take. */
    public const array NAMES = [self::PAGINATION, self::PROBLEM, self::VIOLATION];

    /**
     * @return array<string, array<string, mixed>>
     */
    public static function all(): array
    {
        return [
            self::PAGINATION => [
                'type' => 'object',
                'properties' => [
                    'hasNext' => ['type' => 'boolean'],
                    'hasPrev' => ['type' => 'boolean'],
                    'count' => ['type' => ['integer', 'null']],
                    'links' => [
                        'type' => 'object',
                        'properties' => [
                            'next' => ['type' => ['string', 'null']],
                            'prev' => ['type' => ['string', 'null']],
                        ],
                        'required' => ['next', 'prev'],
                        'additionalProperties' => false,
                    ],
                ],
                'required' => ['hasNext', 'hasPrev', 'count', 'links'],
                'additionalProperties' => false,
            ],
            self::PROBLEM => [
                'type' => 'object',
                'properties' => [
                    'type' => ['type' => 'string'],
                    'title' => ['type' => 'string'],
                    'status' => ['type' => 'integer'],
                    'detail' => ['type' => 'string'],
                    'instance' => ['type' => 'string'],
                    'correlation-id' => ['type' => 'string'],
                    // Present on `validation-failed`, absent on every other type.
                    'violations' => [
                        'type' => 'array',
                        'items' => ['$ref' => '#/components/schemas/' . self::VIOLATION],
                    ],
                ],
                'required' => ['type', 'title', 'status', 'instance', 'correlation-id'],
                // The error contract lets a problem type add members of its own (`debug` outside production,
                // per-type context such as `bankId`), so the object stays open.
                'additionalProperties' => true,
            ],
            self::VIOLATION => [
                'type' => 'object',
                'properties' => [
                    'field' => ['type' => 'string'],
                    'message' => ['type' => 'string'],
                    'code' => ['type' => 'string'],
                ],
                'required' => ['field', 'message', 'code'],
                'additionalProperties' => false,
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function problemResponse(): array
    {
        return [
            'description' => 'Any refusal, as an RFC 9457 problem document.',
            'content' => [
                'application/problem+json' => ['schema' => ['$ref' => '#/components/schemas/' . self::PROBLEM]],
            ],
        ];
    }
}
