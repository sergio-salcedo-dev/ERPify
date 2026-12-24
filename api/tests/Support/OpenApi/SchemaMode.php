<?php

declare(strict_types=1);

namespace Erpify\Tests\Support\OpenApi;

/**
 * Which direction a schema describes. They differ in what the wire admits beyond the declared members — a
 * response carries exactly them, a strict payload refuses anything else, a permissive one ignores it — and a
 * query string differs once more: it cannot carry `null`, so a nullable member is one that may be absent.
 *
 * @internal contract-generator support
 */
enum SchemaMode
{
    public function admitsUnknownMembers(): bool
    {
        return self::Payload === $this || self::Query === $this;
    }
    case Response;
    case StrictPayload;
    case Payload;
    case Query;
}
