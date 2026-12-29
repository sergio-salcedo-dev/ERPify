<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Infrastructure\Security;

use Symfony\Component\HttpFoundation\Request;

/**
 * Whether the person still has to say where they want to work. A sign-in that had nothing to go by opened one of their
 * organizations, and the page asks.
 *
 * It lives in the browser's session: the question belongs to that sign-in, and ends with it.
 */
final class OrganizationChoice
{
    private const string OWED = '_iam_organization_choice_owed';

    public static function owe(Request $request): void
    {
        $request->getSession()->set(self::OWED, true);
    }

    public static function settle(Request $request): void
    {
        $request->getSession()->remove(self::OWED);
    }

    public static function isOwed(Request $request): bool
    {
        return $request->hasSession() && true === $request->getSession()->get(self::OWED);
    }
}
