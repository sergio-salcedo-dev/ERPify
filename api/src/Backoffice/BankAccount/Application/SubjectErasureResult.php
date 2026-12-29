<?php

declare(strict_types=1);

namespace Erpify\Backoffice\BankAccount\Application;

/**
 * The outcome of a GDPR subject erasure: the scope it targeted, how the subject stood when it began, whether a live
 * record was removed and whether its key was destroyed. Either of the last two being true means something was
 * forgotten. With both false, only {@see SubjectStanding::NothingLeft} means the subject is erased, by an earlier run;
 * under the other two nothing was erased, and the id or the organization is not the right one.
 */
final readonly class SubjectErasureResult
{
    private function __construct(
        public string $encryptionScopeId,
        public SubjectStanding $standing,
        public bool $liveRecordErased,
        public bool $keyDestroyed,
    ) {
    }

    public static function erased(string $encryptionScopeId, bool $liveRecordErased, bool $keyDestroyed): self
    {
        return new self($encryptionScopeId, SubjectStanding::ToErase, $liveRecordErased, $keyDestroyed);
    }

    public static function untouched(string $encryptionScopeId, SubjectStanding $standing): self
    {
        return new self($encryptionScopeId, $standing, false, false);
    }

    public function erasedAnything(): bool
    {
        return $this->liveRecordErased || $this->keyDestroyed;
    }
}
