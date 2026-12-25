<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Application;

use Erpify\Iam\Identity\Domain\MailRecipient;
use SensitiveParameter;

/**
 * The notices an enabled second factor owes, each a pure heads-up with no link, no token, no code and no secret.
 * The four a factor's row accumulates are sent from the identity maintenance tick ({@see NotifySecondStepNotices}),
 * never from the request that caused them, so a refused code costs its request no mail work; the two that end a
 * credential act — the factor turned off, its recovery codes replaced — are sent by that act after its commit,
 * best effort, because their requester already knows the act happened. The administrative reset is a third such act,
 * and its requester is someone else: it tells the owner, and the other active administrators when the account holds
 * `ADMIN`.
 */
interface SecondStepNoticeEmailSender
{
    /** To the owner: the second step locked after repeated wrong codes, so someone holds the password. */
    public function sendLockNotice(#[SensitiveParameter] MailRecipient $recipient): void;

    /**
     * To the owner: the second step locked after repeated wrong codes, and a recovery code lifted the lock before this
     * notice could tell the lock itself.
     */
    public function sendLiftedLockNotice(#[SensitiveParameter] MailRecipient $recipient): void;

    /** To another active administrator: an administrator account's second step locked, lifted since or not. */
    public function sendAdministratorAlert(#[SensitiveParameter] MailRecipient $recipient): void;

    /** To the owner: wrong codes were entered on the account before a correct one. */
    public function sendClearedFailuresNotice(#[SensitiveParameter] MailRecipient $recipient): void;

    /** To the owner: `$uses` recovery codes of the account's second factor were used since the last such notice. */
    public function sendRecoveryCodeUsedNotice(#[SensitiveParameter] MailRecipient $recipient, int $uses): void;

    /** To the owner: a new set of recovery codes was issued and every earlier code stopped working. */
    public function sendRecoveryCodesReplacedNotice(#[SensitiveParameter] MailRecipient $recipient): void;

    /**
     * To the owner: two-step verification was turned off — and what its row still owed the owner when it went: the
     * recovery codes used, the wrong codes cleared, and a lock not yet told.
     */
    public function sendFactorDisabledNotice(
        #[SensitiveParameter]
        MailRecipient $recipient,
        UntoldSecondStepFacts $untold,
    ): void;

    /**
     * To the owner: two-step verification on the account was reset (by an administrator or by the operator) and every
     * session signed in to it was ended — with what its row still owed the owner when it went, as the disable notice
     * carries it, and, when its second step was locked, that someone else very likely knows the password.
     */
    public function sendFactorResetNotice(
        #[SensitiveParameter]
        MailRecipient $recipient,
        UntoldSecondStepFacts $untold,
    ): void;

    /** To another active administrator: an administrator account's two-step verification was reset. */
    public function sendFactorResetAdministratorAlert(#[SensitiveParameter] MailRecipient $recipient): void;
}
