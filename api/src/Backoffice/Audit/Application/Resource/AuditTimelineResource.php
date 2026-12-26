<?php

declare(strict_types=1);

namespace Erpify\Backoffice\Audit\Application\Resource;

/**
 * Wire contract of one audit timeline row (`GET /audit/timeline`). Plain, flat, scalar-only: the
 * serialized object is this DTO, never an entity. Every field is a string the mapper pre-formats,
 * except the two erasure booleans — the materialised GDPR-erasure state of each axis, surfaced in the
 * slim row so an erased subject reads as such without lifting the more sensitive `ip`/`user_agent`.
 * Both axes travel because both can be anonymised independently, and a consumer that cannot tell a
 * pseudonym from a live identifier will offer the pseudonym as one: `resourceErased` is what lets it
 * refuse, exactly as `actorErased` already does on the other axis.
 * `occurredOn` is an ISO-8601 string at microsecond precision (forensic instant);
 * `actorId`/`resourceType`/`resourceId` are null when the record carries no actor/resource, and `correlationId`
 * is null on a record an erasure anonymised and on the evidence of that erasure.
 *
 * The detail-only fields (`ip`, `userAgent`, `metadata`) are intentionally absent from the timeline
 * view; they belong to the investigation detail view.
 */
final readonly class AuditTimelineResource
{
    /** ISO-8601 with the microsecond fraction `occurred_on` (TIMESTAMPTZ(6)) carries. */
    public const string OCCURRED_ON_FORMAT = 'Y-m-d\TH:i:s.uP';

    public function __construct(
        public string $id,
        public string $occurredOn,
        public string $level,
        public string $action,
        public string $actorType,
        public ?string $actorId,
        public ?string $correlationId,
        public ?string $resourceType,
        public ?string $resourceId,
        public bool $actorErased,
        public bool $resourceErased,
    ) {
    }
}
