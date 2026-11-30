<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Iam\Identity\Application;

use Erpify\Shared\Crypto\Application\Keystore;
use Erpify\Shared\Crypto\Application\WrappedDek;
use Erpify\Shared\Crypto\Domain\DestroyReason;
use Erpify\Shared\Crypto\Domain\EncryptionScopeId;
use Erpify\Shared\Crypto\Domain\KeyState;
use Override;

/**
 * A {@see Keystore} that records, for every destroy, whether the unit of work it was handed was open at that moment —
 * so a test can fail when a key is destroyed outside the transaction that deletes the row it sealed.
 *
 * @internal
 */
final class TransactionWitnessingKeystore implements Keystore
{
    /** @var list<bool> one entry per destroy: whether it ran inside the unit of work */
    public array $destroyedInside = [];

    public function __construct(
        private readonly Keystore $inner,
        private readonly InlineTransactionManager $transactions,
    ) {
    }

    #[Override]
    public function wrappedDekFor(EncryptionScopeId $scope): ?WrappedDek
    {
        return $this->inner->wrappedDekFor($scope);
    }

    #[Override]
    public function wrappedDeksFor(array $scopes): array
    {
        return $this->inner->wrappedDeksFor($scopes);
    }

    #[Override]
    public function store(EncryptionScopeId $scope, WrappedDek $dek): void
    {
        $this->inner->store($scope, $dek);
    }

    #[Override]
    public function destroy(EncryptionScopeId $scope, DestroyReason $reason): bool
    {
        $this->destroyedInside[] = $this->transactions->inside;

        return $this->inner->destroy($scope, $reason);
    }

    #[Override]
    public function lockState(EncryptionScopeId $scope): KeyState
    {
        return $this->inner->lockState($scope);
    }
}
