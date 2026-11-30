<?php

declare(strict_types=1);

namespace Erpify\Shared\Crypto\Domain;

/**
 * Why a scope's key was destroyed, recorded on the keystore tombstone. The reasons are not interchangeable: an
 * `Erasure` tombstone answers to a recorded erasure and is reconciled against it, while an `AbortedUpload` tombstone
 * closes a scope whose write never completed and a `CredentialRetired` one closes the key of a credential its holder
 * or an administrator removed while the person stays. Neither of those two erased anybody, so neither has an erasure
 * to be reconciled with.
 */
enum DestroyReason: string
{
    case AbortedUpload = 'aborted-upload';
    case CredentialRetired = 'credential-retired';
    case Erasure = 'erasure';
}
