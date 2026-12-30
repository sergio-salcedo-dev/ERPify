<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Application;

/**
 * What {@see EraseSubjectReferences} rewrote or removed, and the pseudonym it left where the person's id was.
 */
final readonly class ErasedSubjectReferences
{
    public function __construct(
        public string $pseudonym,
        public int $auditRows,
        public int $resourceRows,
        public int $eventRows,
        public int $sessions,
        public int $invitations,
        public int $contextReferences,
    ) {
    }

    public function total(): int
    {
        return $this->auditRows
            + $this->resourceRows
            + $this->eventRows
            + $this->sessions
            + $this->invitations
            + $this->contextReferences;
    }

    /**
     * The part of the compliance entry these passes account for, under the names the whole erasure uses.
     *
     * @return array<string, int|string>
     */
    public function evidence(): array
    {
        return [
            'affected_rows' => $this->auditRows,
            'anonymized_actor_id' => $this->pseudonym,
            'anonymized_resource_rows' => $this->resourceRows,
            'anonymized_event_rows' => $this->eventRows,
            'sessions_deleted' => $this->sessions,
            'invitations_deleted' => $this->invitations,
            'context_references_erased' => $this->contextReferences,
        ];
    }
}
