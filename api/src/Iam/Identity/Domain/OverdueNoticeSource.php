<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Domain;

/** The rows a security notice can be owed from. */
enum OverdueNoticeSource: string
{
    case AdministratorAlert = 'administrator-alert';

    case SignInLockout = 'sign-in-lockout';

    case SecondStep = 'second-step';
}
