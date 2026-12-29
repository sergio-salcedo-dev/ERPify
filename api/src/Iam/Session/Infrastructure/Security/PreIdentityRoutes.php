<?php

declare(strict_types=1);

namespace Erpify\Iam\Session\Infrastructure\Security;

/**
 * The public routes that act for no organization, whatever session comes with the request.
 *
 * Whoever calls them is known by what they send — an address, a token, a secret — and not by the cookie in the browser,
 * which may belong to somebody else. Acting for the organization of that cookie would put what the request does to one
 * person in the trail of another person's organization, where its readers learn that the address exists.
 *
 * The sign-in is public too and is not here: the session it is admitted with is the one it has just minted, and one it
 * refuses never reaches the listener that would read this. A gate compares the list with the firewall's exemptions.
 */
final class PreIdentityRoutes
{
    public const array NAMES = [
        'frontoffice_health',
        'iam_invitation_accept',
        'identity_forgot_password',
        'identity_redeem_recovery_secret',
        'identity_reset_password',
    ];
}
