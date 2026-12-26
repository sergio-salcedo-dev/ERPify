<?php

declare(strict_types=1);

namespace Erpify\Tests\Support\OpenApi;

/**
 * What one controller action states about its own request and response, as far as its code can be read.
 *
 * A facet the reader could not derive is not left empty: its name maps to the reason in `$underivable`, and
 * the document generator refuses to go on until the untyped-operations registry answers for it.
 *
 * @internal contract-generator support
 */
final readonly class OperationShape
{
    public const string REQUEST = 'request';

    public const string RESPONSE = 'response';

    /**
     * @param class-string|null     $body        the DTO the request body is mapped into
     * @param list<class-string>    $query       the DTOs the query string is mapped into, in parameter order
     * @param array<string, string> $pathTypes   path placeholder → JSON Schema type, for the ones the action binds
     * @param list<ResponseShape>   $responses   sorted by status; empty when the response is underivable
     * @param array<string, string> $underivable facet (`request` / `response`) → why it could not be read
     */
    public function __construct(
        public ?string $body,
        public bool $strictBody,
        public array $query,
        public array $pathTypes,
        public array $responses,
        public array $underivable,
    ) {
    }
}
