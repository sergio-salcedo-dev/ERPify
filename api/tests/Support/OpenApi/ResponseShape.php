<?php

declare(strict_types=1);

namespace Erpify\Tests\Support\OpenApi;

/**
 * One answer an action can give: a status, and what the body under it is built from.
 *
 * @internal contract-generator support
 */
final readonly class ResponseShape
{
    /**
     * @param list<class-string> $resources the resource DTOs the envelope may hold — one, or the alternatives of a
     *                                      mapper that returns a union; empty exactly when the kind has no body
     */
    public function __construct(
        public int $status,
        public ResponseKind $kind,
        public array $resources = [],
    ) {
    }

    public function sameBodyAs(self $other): bool
    {
        return $this->kind === $other->kind && $this->resources === $other->resources;
    }
}
