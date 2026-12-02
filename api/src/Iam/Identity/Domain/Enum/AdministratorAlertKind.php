<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Domain\Enum;

/**
 * What an {@see \Erpify\Iam\Identity\Domain\Entity\OwedAdministratorAlert} tells the other active administrators
 * about the identity it names. The backed value is the stored `kind`, so renaming a case is a migration.
 */
enum AdministratorAlertKind: string
{
    /**
     * The identity's second step locked at its tenth consecutive refused code. Owed from the refusal that tripped
     * it, whatever happens to the factor afterwards; delivered only while the identity holds `ADMIN`.
     */
    case SecondStepLock = 'second-step-lock';

    /**
     * Another administrator, or the operator's command line, reset the second factor of an identity holding
     * `ADMIN`. Owed from the reset's own transaction.
     */
    case FactorReset = 'factor-reset';
}
