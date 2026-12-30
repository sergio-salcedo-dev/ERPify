<?php

declare(strict_types=1);

namespace Erpify\Shared\Privacy\Application;

use Override;

/**
 * Every module's {@see PersonReferenceErasure}, run as one. It is what the identity erasure and its re-sweep
 * are handed, so a module joins the erasure by implementing the contract and neither consumer is edited.
 *
 * It answers each holder's count apart. A holder that fails stops the chain with its own exception, which
 * aborts the caller's transaction.
 *
 * The order of the holders carries no meaning, and that rests on a contract every implementer must honour:
 * lock rows of your own tables only. Two implementers that each locked the other's rows could deadlock here.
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
    public function eraseReferencesTo(string $subjectId, ?string $organizationId = null): ErasedPersonReferences
    {
        $erased = ErasedPersonReferences::none();

        foreach ($this->erasures as $erasure) {
            $erased = $erased->with($erasure->eraseReferencesTo($subjectId, $organizationId));
        }

        return $erased;
    }
}
