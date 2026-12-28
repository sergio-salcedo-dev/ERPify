<?php

declare(strict_types=1);

namespace Erpify\Tests\Support;

/**
 * What the repository states about one route, read off the manifest and the committed OpenAPI document: the
 * facts a line of `api/.tenant-isolation-policy` has to answer for.
 *
 * @internal test support
 */
final readonly class TenantRoute
{
    /**
     * @param list<string> $pathParameters
     * @param list<string> $bodyProperties      every property of the documented payload
     * @param list<string> $uuidBodyProperties  those of them, nested ones included, that name a row by id
     * @param list<string> $uuidQueryParameters the parameters of the query string that do
     *
     * @SuppressWarnings("PHPMD.BooleanArgumentFlag") facts of the route, stored as they arrive
     */
    public function __construct(
        public string $name,
        public array $pathParameters = [],
        public array $bodyProperties = [],
        public array $uuidBodyProperties = [],
        public array $uuidQueryParameters = [],
        public bool $isPaginated = false,
        public bool $hasUndocumentedBody = false,
        public bool $isPublic = false,
    ) {
    }
}
