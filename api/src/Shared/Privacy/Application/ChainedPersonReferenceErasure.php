<?php

declare(strict_types=1);

namespace Erpify\Shared\Privacy\Application;

use Override;

/**
 * Every context's {@see PersonReferenceErasure}, run as one. It is what the identity erasure and its re-sweep
 * are handed, so a context joins the erasure by implementing the contract and neither consumer is edited.
 *
 * The count it answers is the sum over the contexts. Their order carries no meaning and cannot form a lock
 * cycle, because each implementation locks rows of its own tables only.
 */
final readonly class ChainedPersonReferenceErasure implements PersonReferenceErasure
{
    /**
     * @param iterable<PersonReferenceErasure> $erasures
     */
    public function __construct(
        private iterable $erasures,
    ) {
    }

    #[Override]
    public function eraseReferencesTo(string $subjectId): int
    {
        $erased = 0;

        foreach ($this->erasures as $erasure) {
            $erased += $erasure->eraseReferencesTo($subjectId);
        }

        return $erased;
    }
}
