<?php

declare(strict_types=1);

namespace Erpify\Documents\Document\Application\Resource;

/**
 * Wire contract of a series erasure: the versions this call erased, newest first, and the versions still not `Erased`
 * when it finished. The series is erased only when `remaining` is empty: a run that spends its time budget answers with
 * what it left and a failed run answers an error, and the operator repeats either.
 */
final readonly class SeriesErasureResource
{
    /**
     * @param list<string> $erased
     * @param list<string> $remaining
     */
    public function __construct(
        public string $seriesId,
        public array $erased,
        public array $remaining,
    ) {
    }
}
