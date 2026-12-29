<?php

declare(strict_types=1);

namespace Erpify\Documents\Document\Domain\Erasure;

/** The organization an encryption scope belongs to, and its document when one was filed. */
final readonly class ScopeOwner
{
    public function __construct(
        public string $organizationId,
        public ?string $documentId,
    ) {
    }
}
