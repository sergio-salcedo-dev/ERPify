<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Application;

/**
 * What {@see EraseSubjectByAddress} removed: the erasure of the account the address had, or how many pending
 * invitations went when it had none.
 */
final readonly class AddressErasureResult
{
    private function __construct(
        public ?string $subjectId,
        public ?FulfilIdentityErasureResult $erasure,
        public int $invitationsDeleted,
    ) {
    }

    public static function ofAccount(string $subjectId, FulfilIdentityErasureResult $erasure): self
    {
        return new self($subjectId, $erasure, $erasure->invitationsDeleted);
    }

    public static function ofNoAccount(int $invitationsDeleted): self
    {
        return new self(null, null, $invitationsDeleted);
    }
}
