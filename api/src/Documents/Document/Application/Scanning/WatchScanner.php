<?php

declare(strict_types=1);

namespace Erpify\Documents\Document\Application\Scanning;

use DateTimeImmutable;
use DateTimeInterface;
use Erpify\Documents\Document\Domain\Scanning\DocumentScanBacklog;
use Erpify\Documents\Document\Domain\Scanning\MalwareScanner;
use Erpify\Documents\Document\Domain\Scanning\ScannerCondition;
use Erpify\Documents\Document\Domain\Scanning\StandingCondition;
use Erpify\Documents\Document\Domain\Scanning\StandingConditions;
use Erpify\Documents\Document\Domain\ScanPolicy;
use Erpify\Shared\Clock\Domain\Clock;
use Psr\Log\LoggerInterface;

/**
 * Says what is wrong with the scanner itself, told by the scan sweep what its probe found: that it does not answer
 * while documents wait, and that its signatures are too old to trust alone. Each is reported once it has stood for
 * {@see ScanPolicy::CONDITION_REPORTED_AFTER_SECONDS}, again at its own interval while it lasts, and once more when it
 * ends, if it was reported.
 *
 * It decides nothing about a document. An outage moves no counter, and a clean answer from stale signatures is a clean
 * answer: `docs/adr/documents-custody-log.md` D8.
 */
final readonly class WatchScanner
{
    public function __construct(
        private MalwareScanner $scanner,
        private DocumentScanBacklog $backlog,
        private StandingConditions $conditions,
        private Clock $clock,
        private LoggerInterface $logger,
    ) {
    }

    /** The probe of this pass failed. */
    public function silent(): void
    {
        $outage = $this->standing(ScannerCondition::Silent);

        if (!$this->isDue(ScannerCondition::Silent, $outage)) {
            return;
        }

        // Counted only when a line is due, so a pass costs no read over the documents.
        $waiting = $this->backlog->waitingForAScan();

        if (0 < $waiting) {
            $this->report(
                ScannerCondition::Silent,
                $outage,
                'The malware scanner does not answer and documents wait for it.',
                ['since' => $outage->since->format(DateTimeInterface::ATOM), 'waiting' => $waiting],
            );
        }
    }

    /** The probe of this pass succeeded. */
    public function answered(): void
    {
        $this->end(ScannerCondition::Silent, 'The malware scanner answers again.');
        $publishedAt = $this->scanner->signaturesPublishedAt();

        if ($this->areFresh($publishedAt)) {
            $this->end(ScannerCondition::StaleSignatures, 'The malware signatures are fresh again.');

            return;
        }

        $stale = $this->standing(ScannerCondition::StaleSignatures);

        if ($this->isDue(ScannerCondition::StaleSignatures, $stale)) {
            $this->report(
                ScannerCondition::StaleSignatures,
                $stale,
                'The malware signatures are stale or of an unknown age; scans still count.',
                [
                    'publishedAt' => $publishedAt?->format(DateTimeInterface::ATOM),
                    'maxAgeSeconds' => ScanPolicy::SIGNATURES_MAX_AGE_SECONDS,
                ],
            );
        }
    }

    private function areFresh(?DateTimeImmutable $publishedAt): bool
    {
        return $publishedAt instanceof DateTimeImmutable
            && $this->clock->now()->getTimestamp() - $publishedAt->getTimestamp()
                <= ScanPolicy::SIGNATURES_MAX_AGE_SECONDS;
    }

    /** The condition as it stands, begun now when no earlier pass left it. */
    private function standing(ScannerCondition $condition): StandingCondition
    {
        $standing = $this->conditions->find($condition);

        if (!$standing instanceof StandingCondition) {
            $standing = new StandingCondition($this->clock->now());
            $this->conditions->keep($condition, $standing);
        }

        return $standing;
    }

    private function isDue(ScannerCondition $condition, StandingCondition $standing): bool
    {
        return $standing->isDue(
            $this->clock->now(),
            ScanPolicy::CONDITION_REPORTED_AFTER_SECONDS,
            $condition->reportedEverySeconds(),
        );
    }

    /**
     * @param array<string, int|string|null> $context
     */
    private function report(
        ScannerCondition $condition,
        StandingCondition $standing,
        string $message,
        array $context,
    ): void {
        $this->logger->error($message, $context);
        $this->conditions->keep($condition, $standing->reported($this->clock->now()));
    }

    private function end(ScannerCondition $condition, string $message): void
    {
        $standing = $this->conditions->find($condition);

        if (!$standing instanceof StandingCondition) {
            return;
        }

        $this->conditions->forget($condition);

        if ($standing->wasReported()) {
            $this->logger->notice($message, ['since' => $standing->since->format(DateTimeInterface::ATOM)]);
        }
    }
}
