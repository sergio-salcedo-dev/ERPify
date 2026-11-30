<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Application;

use SensitiveParameter;

/**
 * The four notices an enabled second factor's row can owe, each a pure heads-up with no link, no token, no code and
 * no secret, sent from the identity maintenance tick ({@see NotifySecondStepNotices}) and never from the request
 * that caused them, so a refused code costs its request no mail work.
 */
interface SecondStepNoticeEmailSender
{
    /** To the owner: the second step locked after repeated wrong codes, so someone holds the password. */
    public function sendLockNotice(#[SensitiveParameter] string $recipientEmail): void;

    /** To another active administrator: an administrator account's second step locked. */
    public function sendAdministratorAlert(#[SensitiveParameter] string $recipientEmail): void;

    /** To the owner: wrong codes were entered on the account before a correct one. */
    public function sendClearedFailuresNotice(#[SensitiveParameter] string $recipientEmail): void;

    /** To the owner: a recovery code of the account's second factor was used. */
    public function sendRecoveryCodeUsedNotice(#[SensitiveParameter] string $recipientEmail): void;
}
