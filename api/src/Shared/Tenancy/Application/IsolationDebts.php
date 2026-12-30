<?php

declare(strict_types=1);

namespace Erpify\Shared\Tenancy\Application;

/**
 * What still keeps one organization of this installation from being isolated from another: with none, a second
 * organization may exist.
 */
interface IsolationDebts
{
    /**
     * Whatever cannot be read is answered as a debt, because nobody can tell that it is settled.
     *
     * @return list<string> one sentence per debt, for the operator; empty when the installation may hold several
     */
    public function outstanding(): array;
}
