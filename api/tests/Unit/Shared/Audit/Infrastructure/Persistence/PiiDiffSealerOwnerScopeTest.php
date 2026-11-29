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
 * The sealer's branch for a dependent row whose personal data belongs to its owner's subject.
 *
 * @internal
 */
#[CoversClass(PiiDiffSealer::class)]
final class PiiDiffSealerOwnerScopeTest extends TestCase
{
    private const string KEK = '0123456789abcdef0123456789abcdef';

    #[Test]
    public function itSealsADependentRowUnderItsOwnersScopeSoTheOwnersErasureShredsIt(): void
    {
        $keystore = new InMemoryKeystore();
        $encryptor = new SodiumEnvelopeEncryptor(new ScopeKeyring($keystore, self::KEK));
        $sealer = new PiiDiffSealer(new ReflectionPersonalDataClassifier(), $encryptor);
        $linkId = Uuid::generate();
        $ownerId = Uuid::generate();
        $auditLogId = Uuid::generate();

        $sealed = $sealer->seal(new OwnerScopedAuditedFake($linkId, $ownerId), ['changes' => [
            'secret' => ['old' => 'document-of-the-holder', 'new' => null],
        ]], $auditLogId);

        $this->assertSame('BankAccount:' . $ownerId, $sealed->encryptionScopeId, "the owner's scope, not the link's");
        $this->assertStringNotContainsString(
            'document-of-the-holder',
            \json_encode($sealed->metadata, JSON_THROW_ON_ERROR),
        );
        $this->assertSame(
            'document-of-the-holder',
            $encryptor->decrypt(
                EncryptionScopeId::of('BankAccount', $ownerId),
                $this->ciphertextOf($sealed->metadata),
                AuditPiiAad::for('secret', PiiFieldPosition::Old, $auditLogId)->toString(),
            ),
            "it opens under the owner's key, which the owner's erasure destroys",
        );
    }

    /**
     * @param array<string, mixed> $metadata
     */
    private function ciphertextOf(array $metadata): string
    {
        $changes = $metadata['changes'] ?? null;
        $this->assertIsArray($changes);
        $slot = $changes['secret'] ?? null;
        $this->assertIsArray($slot);
        $sealedValue = $slot['old'] ?? null;
        $this->assertIsArray($sealedValue);
        $ciphertext = $sealedValue[PiiDiffSealer::ENCRYPTED_MARKER] ?? null;
        $this->assertIsString($ciphertext);

        return $ciphertext;
    }
}
