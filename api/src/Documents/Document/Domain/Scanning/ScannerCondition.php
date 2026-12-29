<?php

declare(strict_types=1);

namespace Erpify\Documents\Document\Domain\Scanning;

use Erpify\Documents\Document\Domain\ScanPolicy;

/**
 * What can be wrong with the scanner itself, whatever document it is asked about. The value is the key the condition
 * is kept under between passes.
 */
enum ScannerCondition: string
{
    /** Seconds between two reports of a condition that goes on. */
    public function reportedEverySeconds(): int
    {
        return match ($this) {
            self::Silent => ScanPolicy::OUTAGE_REPORTED_EVERY_SECONDS,
            self::StaleSignatures => ScanPolicy::STALE_SIGNATURES_REPORTED_EVERY_SECONDS,
        };
    }
    case Silent = 'silent';

    case StaleSignatures = 'stale-signatures';
}
