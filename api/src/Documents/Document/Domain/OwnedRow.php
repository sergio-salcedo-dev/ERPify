<?php

declare(strict_types=1);

namespace Erpify\Documents\Document\Domain;

/** A document or an upload intent a sweep found, with the organization to act for when it writes it. */
final readonly class OwnedRow
{
    public function __construct(
        public string $organizationId,
        public string $id,
    ) {
    }
}
