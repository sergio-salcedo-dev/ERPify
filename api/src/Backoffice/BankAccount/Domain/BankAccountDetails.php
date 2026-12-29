<?php

declare(strict_types=1);

namespace Erpify\Backoffice\BankAccount\Domain;

use Erpify\Shared\Kernel\Domain\Enum\Currency;

/**
 * What a person states about a bank account, on creating it and on editing it alike. The IBAN and the BIC are held in
 * the form they are stored in, so two spellings of one account are equal here before anything compares them.
 */
final readonly class BankAccountDetails
{
    public string $iban;

    public ?string $bic;

    public function __construct(
        public string $holderName,
        string $iban,
        ?string $bic = null,
        public ?string $alias = null,
        public Currency $currency = Currency::EUR,
    ) {
        $this->iban = Iban::canonicalize($iban);
        $this->bic = self::canonicalizeBic($bic);
    }

    /**
     * Spaces go first because the `Bic` constraint strips them before it validates, so a grouped "DEUT DEFF" is
     * accepted at the edge and must not then persist with the space inside.
     *
     * An absent BIC is the empty value `null`: an empty string from a direct API caller (the constraint skips empty
     * input) would otherwise persist as `''` and surface as `bic: ""` instead of `null`. The check runs after
     * stripping, so a BIC of nothing but spaces is the same absence rather than a blank string.
     */
    private static function canonicalizeBic(?string $bic): ?string
    {
        $canonical = \str_replace(' ', '', $bic ?? '');

        if ('' === $canonical) {
            return null;
        }

        return \strtoupper($canonical);
    }
}
