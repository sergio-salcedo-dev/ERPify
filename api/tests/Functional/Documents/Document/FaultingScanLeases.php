<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Documents\Document;

use Erpify\Documents\Document\Domain\DocumentState;
use Erpify\Documents\Document\Domain\Scanning\DocumentScanLeases;
use Erpify\Documents\Document\Domain\Scanning\ReturnOutcome;
use Erpify\Documents\Document\Domain\Scanning\ScanClaim;
use Override;
use RuntimeException;

/**
 * The real compare-and-sets with one of them made to fail as a database that dropped mid-statement would: every
 * method delegates, and the one named in `$failing` throws instead. What a sweep does with a transition that raises
 * is the subject; the transitions themselves are proved against Postgres elsewhere.
 */
final readonly class FaultingScanLeases implements DocumentScanLeases
{
    public function __construct(
        private DocumentScanLeases $inner,
        private string $failing,
    ) {
    }

    #[Override]
    public function claim(string $organizationId, string $documentId): ?ScanClaim
    {
        $this->guard(__FUNCTION__);

        return $this->inner->claim($organizationId, $documentId);
    }

    #[Override]
    public function markStreaming(string $organizationId, string $documentId, int $epoch): bool
    {
        $this->guard(__FUNCTION__);

        return $this->inner->markStreaming($organizationId, $documentId, $epoch);
    }

    #[Override]
    public function heartbeat(string $organizationId, string $documentId, int $epoch): bool
    {
        $this->guard(__FUNCTION__);

        return $this->inner->heartbeat($organizationId, $documentId, $epoch);
    }

    #[Override]
    public function settle(string $organizationId, string $documentId, int $epoch, DocumentState $verdict): bool
    {
        $this->guard(__FUNCTION__);

        return $this->inner->settle($organizationId, $documentId, $epoch, $verdict);
    }

    #[Override]
    public function returnToReceived(
        string $organizationId,
        string $documentId,
        int $epoch,
        bool $scannerDown,
        bool $onlyIfLeaseLapsed,
    ): ReturnOutcome {
        $this->guard(__FUNCTION__);

        return $this->inner->returnToReceived($organizationId, $documentId, $epoch, $scannerDown, $onlyIfLeaseLapsed);
    }

    #[Override]
    public function failCapped(string $organizationId, string $documentId): bool
    {
        $this->guard(__FUNCTION__);

        return $this->inner->failCapped($organizationId, $documentId);
    }

    #[Override]
    public function reopen(string $organizationId, string $documentId): bool
    {
        $this->guard(__FUNCTION__);

        return $this->inner->reopen($organizationId, $documentId);
    }

    private function guard(string $method): void
    {
        if ($method === $this->failing) {
            throw new RuntimeException('the database dropped during ' . $method);
        }
    }
}
