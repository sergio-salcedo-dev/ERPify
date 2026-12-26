<?php

declare(strict_types=1);

namespace Erpify\Shared\Http\Infrastructure;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * For a GET that costs or records something. A `SameSite=Lax` cookie travels with a top-level navigation from any
 * site, so a link elsewhere would run it in the caller's name; the browser says where a request comes from in
 * `Sec-Fetch-Site`, which no page can set. A request without the header does not come from a current browser, and
 * passes.
 */
final class SameOriginFetch
{
    /**
     * @throws AccessDeniedHttpException when the browser says that no page of this origin made the request
     */
    public static function ensure(Request $request): void
    {
        if ('same-origin' !== $request->headers->get('Sec-Fetch-Site', 'same-origin')) {
            throw new AccessDeniedHttpException('Cross-site request rejected.');
        }
    }
}
