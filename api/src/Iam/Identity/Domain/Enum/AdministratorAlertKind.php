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
     * The identity's sign-in locked at its tenth consecutive failure, while it was an active administrator of the
     * organization the alert names.
     */
    case SignInLock = 'sign-in-lock';

    /**
     * The identity's second step locked at its tenth consecutive refused code. Owed from the refusal that tripped
     * it, whatever happens to the factor afterwards; delivered to each organization the identity is then an active
     * administrator of.
     */
    case SecondStepLock = 'second-step-lock';

    /**
     * Another administrator, or the operator's command line, reset the second factor of an identity holding
     * `ADMIN` in the organization the alert names. Owed from the reset's own transaction.
     */
    case FactorReset = 'factor-reset';
}
