<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Shared\Audit\Infrastructure\Persistence;

use Erpify\Shared\Audit\Application\AuditPiiAad;
use Erpify\Shared\Audit\Application\PiiFieldPosition;
use Erpify\Shared\Audit\Infrastructure\Persistence\PiiDiffSealer;
use Erpify\Shared\Crypto\Domain\EncryptionScopeId;
use Erpify\Shared\Crypto\Infrastructure\ScopeKeyring;
use Erpify\Shared\Crypto\Infrastructure\SodiumEnvelopeEncryptor;
use Erpify\Shared\Privacy\Infrastructure\ReflectionPersonalDataClassifier;
use Erpify\Shared\Uuid\Domain\Uuid;
use Erpify\Tests\Unit\Shared\Crypto\InMemoryKeystore;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A row that implements `SealedUnderOwnerScope` has its personal fields sealed under the OWNER's scope, not its own,
 * so the owner's erasure — which destroys that scope's key — shreds them.
 *
 * @internal
 */
#[CoversClass(PiiDiffSealer::class)]
final class PiiDiffSealerOwnerScopeTest extends TestCase
{
    private const string KEK = '0123456789abcdef0123456789abcdef';

    #[Test]
    public function aDependentRowIsSealedUnderItsOwnersScopeSoTheOwnersErasureShredsIt(): void
    {
        $encryptor = new SodiumEnvelopeEncryptor(new ScopeKeyring(new InMemoryKeystore(), self::KEK));
        $sealer = new PiiDiffSealer(new ReflectionPersonalDataClassifier(), $encryptor);
        $ownerId = Uuid::generate();
        $auditLogId = Uuid::generate();

        $sealed = $sealer->seal(new OwnerSealedAuditedFake(Uuid::generate(), $ownerId), ['changes' => [
            'secret' => ['old' => null, 'new' => 'owned value'],
        ]], $auditLogId);

        $this->assertSame('BankAccount:' . $ownerId, $sealed->encryptionScopeId);
        $this->assertStringNotContainsString('owned value', \json_encode($sealed->metadata, JSON_THROW_ON_ERROR));

        $changes = $sealed->metadata['changes'] ?? null;
        $this->assertIsArray($changes);
        $slot = $changes['secret'] ?? null;
        $this->assertIsArray($slot);
        $new = $slot['new'] ?? null;
        $this->assertIsArray($new);
        $ciphertext = $new[PiiDiffSealer::ENCRYPTED_MARKER] ?? null;
        $this->assertIsString($ciphertext);

        $this->assertSame(
            'owned value',
            $encryptor->decrypt(
                EncryptionScopeId::of('BankAccount', $ownerId),
                $ciphertext,
                AuditPiiAad::for('secret', PiiFieldPosition::New, $auditLogId)->toString(),
            ),
            'the value is keyed under the owner scope, the one its erasure destroys',
        );
    }
}
