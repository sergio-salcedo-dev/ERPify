<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Shared\Audit\Infrastructure\Double;

use Erpify\Shared\Audit\Application\PersonResourceReferences;
use Override;

/**
 * Fake {@see PersonResourceReferences} that answers per resource type and records which types it was asked about, so a
 * test can show a reader asks for EVERY type that names a person and not only the first one it knew.
 *
 * @internal
 */
final class TypeKeyedPersonResourceReferences implements PersonResourceReferences
{
    /** @var list<string> */
    public array $asked = [];

    /**
     * @param array<string, list<string>> $idsByType resource type => ids still held in the clear
     */
    public function __construct(private readonly array $idsByType)
    {
    }

    #[Override]
    public function unerasedIdsOfType(string $resourceType, ?string $organizationId = null): array
    {
        $this->asked[] = $resourceType;

        return $this->idsByType[$resourceType] ?? [];
    }
}
