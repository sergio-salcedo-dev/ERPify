<?php

declare(strict_types=1);

namespace Erpify\Shared\Images\Domain;

/** An origin some image still derives from, with the organization to act for when its derivatives are released. */
final readonly class OwnedOrigin
{
    public function __construct(
        public string $organizationId,
        public string $id,
    ) {
    }
}
