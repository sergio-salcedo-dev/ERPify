<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Application;

use Erpify\Iam\Identity\Domain\Entity\TotpFactor;

/**
 * What {@see ConfirmTotpFactor} hands back: the factor it enabled, and the statement that its confirming code was
 * accepted for this request — minted where the code was matched, so the adapter re-signing the device carries a
 * statement it received rather than one it asserts.
 */
final readonly class ConfirmedTotpFactor
{
    public function __construct(
        public TotpFactor $factor,
        public SecondStep $secondStep,
    ) {
    }
}
