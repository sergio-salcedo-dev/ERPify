<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Application;

use Erpify\Iam\Identity\Domain\Entity\TotpFactor;
use SensitiveParameter;

/**
 * What {@see ConfirmTotpFactor} hands back: the factor it enabled, and the statement that its confirming code was
 * accepted for this request — minted where the code was matched, so the adapter re-signing the device carries a
 * statement it received rather than one it asserts — and the recovery codes the activation issued, in clear, for
 * the one response that shows them.
 */
final readonly class ConfirmedTotpFactor
{
    /**
     * @param list<string> $recoveryCodes
     */
    public function __construct(
        public TotpFactor $factor,
        public SecondStep $secondStep,
        #[SensitiveParameter]
        public array $recoveryCodes,
    ) {
    }
}
