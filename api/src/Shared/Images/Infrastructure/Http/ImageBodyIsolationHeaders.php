<?php

declare(strict_types=1);

namespace Erpify\Shared\Images\Infrastructure\Http;

use Symfony\Component\HttpFoundation\Response;

/**
 * The two headers that keep a body nobody else may render from being rendered by somebody else, on every route that
 * serves image bytes.
 *
 * **These routes are the only ones in the tree whose body a browser renders.** Every other `/api/*` response is JSON,
 * which is not loadable as a non-CORS subresource and cannot execute; an image route declares a media type read
 * verbatim off the row, on the origin that also serves the PWA. `nosniff` is not the control here — it PINS a
 * declared type rather than questioning it — so a row declaring `text/html` would be markup executing in the PWA's
 * own origin. `default-src 'none'; sandbox` makes the body inert whatever it turns out to be, which is a property of
 * the response rather than of the column.
 *
 * `Cross-Origin-Resource-Policy` answers the other half: an image IS loadable by any page as `<img src>` with no
 * preflight, and with cookies attached when the page is same-site. `cookie_samesite: lax` closes the cross-site case,
 * so what remains is a different origin of the same site — a hostile or compromised subdomain — which would
 * otherwise get a credentialed load and an existence oracle from load/error. The PWA sets this header in its own
 * config; Caddy routes `/api/*` separately, so nothing there reaches this response.
 *
 * **What leaves the process is not this CSP string, under dev and test.** `WebProfilerBundle` is registered for those
 * two environments and its `ContentSecurityPolicyHandler` APPENDS `script-src 'unsafe-inline'` plus a nonce to
 * whatever CSP a response carries — which re-opens on the response exactly the inline execution `default-src 'none'`
 * closes. Production is unaffected because the bundle is not registered there, so this is a property of the toolbar
 * rather than of the policy; it is recorded because the acceptance scenarios assert directives PRESENT rather than
 * the whole header, and that choice would otherwise look like laxity instead of a measurement.
 */
final class ImageBodyIsolationHeaders
{
    private function __construct()
    {
    }

    public static function applyTo(Response $response): void
    {
        $response->headers->set('Content-Security-Policy', "default-src 'none'; sandbox");
        $response->headers->set('Cross-Origin-Resource-Policy', 'same-origin');
    }
}
