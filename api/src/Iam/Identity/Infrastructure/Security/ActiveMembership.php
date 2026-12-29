<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Infrastructure\Security;

use Erpify\Organization\Membership\Domain\MembershipStanding;
use Erpify\Shared\Access\Domain\Role;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * The roles the person signed in holds in the organization their session acts for, read once per request by
 * {@see ActiveMembershipListener}. It is the only place a permission is decided from: the token carries no role,
 * because a token is restored from the cookie's session and would keep one that has been taken away.
 *
 * Nothing bound means no role, and that is the answer wherever nobody was admitted: an anonymous request, a route that
 * proves an identity by itself, a console command, a worker.
 *
 * It is carried by the Request and never held here: this service outlives the request in worker mode, and what it held
 * would be read by the next one.
 */
final readonly class ActiveMembership
{
    private const string ATTRIBUTE = '_iam_active_membership';

    private const string ELSEWHERE = '_iam_works_elsewhere';

    public function __construct(private RequestStack $requests)
    {
    }

    /**
     * @param bool $worksElsewhere whether the person may work in another organization too
     */
    public static function bind(
        Request $request,
        string $userId,
        MembershipStanding $standing,
        bool $worksElsewhere = false,
    ): void {
        $request->attributes->set(self::ATTRIBUTE, [\strtolower($userId), $standing]);
        $request->attributes->set(self::ELSEWHERE, $worksElsewhere);
    }

    public static function isBoundTo(Request $request): bool
    {
        return $request->attributes->has(self::ATTRIBUTE);
    }

    public static function worksElsewhere(Request $request): bool
    {
        return true === $request->attributes->get(self::ELSEWHERE);
    }

    /**
     * The roles of that person, as the bare tokens the policy speaks; none when what is bound is about somebody else.
     *
     * @return list<string>
     */
    public function rolesOf(?string $userId): array
    {
        $bound = $this->requests->getMainRequest()?->attributes->get(self::ATTRIBUTE);

        if (null === $userId || !\is_array($bound)) {
            return [];
        }

        [$of, $standing] = $bound + [null, null];

        if (\strtolower($userId) !== $of || !$standing instanceof MembershipStanding || !$standing->isActive()) {
            return [];
        }

        return \array_map(static fn (Role $role): string => $role->value, $standing->roles);
    }
}
