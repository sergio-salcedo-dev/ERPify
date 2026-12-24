<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Documents\Document;

use Erpify\Shared\Crypto\Application\StreamEnvelopeEncryptor;
use Erpify\Shared\Crypto\Domain\EncryptionScopeId;
use Erpify\Shared\Crypto\Domain\Exception\StreamTransferFailed;
use LogicException;
use Override;

/**
 * A {@see StreamEnvelopeEncryptor} whose `unseal()` hands over the start of a PDF, which its sink takes, and then
 * fails the transfer itself: the shape of a storage read that breaks part-way, which no sink refusal explains.
 *
 * @internal
 */
final class PartWayFailingEncryptor implements StreamEnvelopeEncryptor
{
    #[Override]
    public function seal(EncryptionScopeId $scope, $plaintext, $sealed, string $aad): void
    {
        throw new LogicException('This encryptor only unseals.');
    }

    #[Override]
    public function unseal(EncryptionScopeId $scope, $sealed, $plaintext, string $aad): void
    {
        \fwrite($plaintext, "%PDF-1.7\n");

        throw StreamTransferFailed::forScope($scope);
    }
}
