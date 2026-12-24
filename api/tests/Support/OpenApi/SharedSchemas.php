<?php

declare(strict_types=1);

namespace Erpify\Tests\Support\OpenApi;

/**
 * The two wire shapes no DTO property list carries, because the code that emits them builds an array by
 * hand: the cursor-only pagination envelope and the RFC 9457 problem document.
 *
 * They are the only schemas in the document written rather than derived, and a functional test validates
 * what {@see \Erpify\Shared\Http\Infrastructure\Responder\PaginationMeta::toArray()} and
 * {@see \Erpify\Shared\ErrorContract\Application\ProblemDetails::toArray()} return against them.
 *
 * @internal contract-generator support
 */
final class SharedSchemas
{
    public const string PAGINATION = 'Pagination';

    public const string PROBLEM = 'ProblemDetails';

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
                ],
                'required' => ['type', 'title', 'status', 'instance', 'correlation-id'],
                // Extension members (`violations`, `debug`, per-type context) ride beside the core ones.
                'additionalProperties' => true,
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
