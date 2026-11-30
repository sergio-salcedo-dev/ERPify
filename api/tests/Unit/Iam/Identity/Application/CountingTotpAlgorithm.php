<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Iam\Identity\Application;

use DateTimeImmutable;
use Erpify\Iam\Identity\Domain\TotpAlgorithm;
use Erpify\Iam\Identity\Infrastructure\Security\Rfc6238TotpAlgorithm;
use Override;
use SensitiveParameter;

/**
 * The real algorithm, counting how often a code was matched — the structural witness that every refusal does the
 * same work, a locked factor included.
 *
 * @internal
 */
final class CountingTotpAlgorithm implements TotpAlgorithm
{
    public int $matches = 0;

    private readonly Rfc6238TotpAlgorithm $algorithm;

    public function __construct()
    {
        $this->algorithm = new Rfc6238TotpAlgorithm();
    }

    #[Override]
    public function newSecret(): string
    {
        return $this->algorithm->newSecret();
    }

    #[Override]
    public function matchingStep(
        #[SensitiveParameter]
        string $secret,
        #[SensitiveParameter]
        string $code,
        DateTimeImmutable $at,
        ?int $lastAcceptedStep,
    ): ?int {
        ++$this->matches;

        return $this->algorithm->matchingStep($secret, $code, $at, $lastAcceptedStep);
    }

    #[Override]
    public function encodedSecret(#[SensitiveParameter] string $secret): string
    {
        return $this->algorithm->encodedSecret($secret);
    }

    #[Override]
    public function provisioningUri(
        #[SensitiveParameter]
        string $secret,
        #[SensitiveParameter]
        string $accountName,
    ): string {
        return $this->algorithm->provisioningUri($secret, $accountName);
    }
}
