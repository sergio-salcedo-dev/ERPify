module.exports = [
"[externals]/crypto [external] (crypto, cjs)", ((__turbopack_context__, module, exports) => {

var mod = __turbopack_context__.x("crypto", () => require("crypto"));

module.exports = mod;
}),
"[externals]/next/dist/build/adapter/setup-node-env.external.js [external] (next/dist/build/adapter/setup-node-env.external.js, cjs)", ((__turbopack_context__, module, exports) => {

var mod = __turbopack_context__.x("next/dist/build/adapter/setup-node-env.external.js", () => require("next/dist/build/adapter/setup-node-env.external.js"));

module.exports = mod;
}),
"[externals]/next/dist/server/app-render/action-async-storage.external.js [external] (next/dist/server/app-render/action-async-storage.external.js, cjs)", ((__turbopack_context__, module, exports) => {

var mod = __turbopack_context__.x("next/dist/server/app-render/action-async-storage.external.js", () => require("next/dist/server/app-render/action-async-storage.external.js"));

module.exports = mod;
}),
"[externals]/next/dist/server/app-render/after-task-async-storage.external.js [external] (next/dist/server/app-render/after-task-async-storage.external.js, cjs)", ((__turbopack_context__, module, exports) => {

var mod = __turbopack_context__.x("next/dist/server/app-render/after-task-async-storage.external.js", () => require("next/dist/server/app-render/after-task-async-storage.external.js"));

module.exports = mod;
}),
"[externals]/next/dist/server/app-render/work-async-storage.external.js [external] (next/dist/server/app-render/work-async-storage.external.js, cjs)", ((__turbopack_context__, module, exports) => {

var mod = __turbopack_context__.x("next/dist/server/app-render/work-async-storage.external.js", () => require("next/dist/server/app-render/work-async-storage.external.js"));

module.exports = mod;
}),
"[externals]/next/dist/server/app-render/work-unit-async-storage.external.js [external] (next/dist/server/app-render/work-unit-async-storage.external.js, cjs)", ((__turbopack_context__, module, exports) => {

var mod = __turbopack_context__.x("next/dist/server/app-render/work-unit-async-storage.external.js", () => require("next/dist/server/app-render/work-unit-async-storage.external.js"));

module.exports = mod;
}),
"[externals]/next/dist/server/lib/incremental-cache/memory-cache.external.js [external] (next/dist/server/lib/incremental-cache/memory-cache.external.js, cjs)", ((__turbopack_context__, module, exports) => {

var mod = __turbopack_context__.x("next/dist/server/lib/incremental-cache/memory-cache.external.js", () => require("next/dist/server/lib/incremental-cache/memory-cache.external.js"));

module.exports = mod;
}),
"[externals]/next/dist/server/lib/incremental-cache/shared-cache-controls.external.js [external] (next/dist/server/lib/incremental-cache/shared-cache-controls.external.js, cjs)", ((__turbopack_context__, module, exports) => {

var mod = __turbopack_context__.x("next/dist/server/lib/incremental-cache/shared-cache-controls.external.js", () => require("next/dist/server/lib/incremental-cache/shared-cache-controls.external.js"));

module.exports = mod;
}),
"[externals]/next/dist/server/lib/incremental-cache/tags-manifest.external.js [external] (next/dist/server/lib/incremental-cache/tags-manifest.external.js, cjs)", ((__turbopack_context__, module, exports) => {

var mod = __turbopack_context__.x("next/dist/server/lib/incremental-cache/tags-manifest.external.js", () => require("next/dist/server/lib/incremental-cache/tags-manifest.external.js"));

module.exports = mod;
}),
"[externals]/next/dist/server/lib/router-utils/instrumentation-globals.external.js [external] (next/dist/server/lib/router-utils/instrumentation-globals.external.js, cjs)", ((__turbopack_context__, module, exports) => {

var mod = __turbopack_context__.x("next/dist/server/lib/router-utils/instrumentation-globals.external.js", () => require("next/dist/server/lib/router-utils/instrumentation-globals.external.js"));

module.exports = mod;
}),
"[externals]/next/dist/server/runtime-reacts.external.js [external] (next/dist/server/runtime-reacts.external.js, cjs)", ((__turbopack_context__, module, exports) => {

var mod = __turbopack_context__.x("next/dist/server/runtime-reacts.external.js", () => require("next/dist/server/runtime-reacts.external.js"));

module.exports = mod;
}),
"[externals]/node:async_hooks [external] (node:async_hooks, cjs)", ((__turbopack_context__, module, exports) => {

var mod = __turbopack_context__.x("node:async_hooks", () => require("node:async_hooks"));

module.exports = mod;
}),
"[externals]/node:path [external] (node:path, cjs)", ((__turbopack_context__, module, exports) => {

var mod = __turbopack_context__.x("node:path", () => require("node:path"));

module.exports = mod;
}),
"[externals]/node:stream [external] (node:stream, cjs)", ((__turbopack_context__, module, exports) => {

var mod = __turbopack_context__.x("node:stream", () => require("node:stream"));

module.exports = mod;
}),
"[externals]/path [external] (path, cjs)", ((__turbopack_context__, module, exports) => {

var mod = __turbopack_context__.x("path", () => require("path"));

module.exports = mod;
}),
"[project]/src/context/shared/content-security-policy/domain/contentSecurityPolicy.ts [middleware] (ecmascript)", ((__turbopack_context__) => {
"use strict";

/**
 * The document Content-Security-Policy, built per request.
 *
 * `script-src` carries a per-request nonce plus `'strict-dynamic'` and never
 * `'unsafe-inline'`: Next stamps the nonce onto every framework, bundle and
 * hydration script it renders (it parses it out of the request's own
 * `Content-Security-Policy` header), and `'strict-dynamic'` lets those trusted
 * scripts load their chunks. `'self'` stays as the fallback for browsers that
 * predate `'strict-dynamic'` — a browser that understands it ignores the
 * allow-list sources, so `'self'` widens nothing for them. `style-src` keeps
 * `'unsafe-inline'`: React `style` attributes cannot carry a nonce.
 *
 * `'unsafe-eval'` exists only for development (React/Turbopack debugging).
 */ __turbopack_context__.s([
    "apiOriginFrom",
    ()=>apiOriginFrom,
    "buildContentSecurityPolicy",
    ()=>buildContentSecurityPolicy,
    "mintNonce",
    ()=>mintNonce
]);
function mintNonce() {
    const bytes = crypto.getRandomValues(new Uint8Array(16));
    return btoa(String.fromCodePoint(...bytes));
}
function apiOriginFrom(raw) {
    const trimmed = raw?.trim();
    if (!trimmed) return "";
    try {
        const url = new URL(trimmed);
        return `${url.protocol}//${url.host}`;
    } catch  {
        return "";
    }
}
function buildContentSecurityPolicy(options) {
    const { nonce, isProduction, apiOrigin } = options;
    return [
        "default-src 'self'",
        `script-src 'self' 'nonce-${nonce}' 'strict-dynamic'${isProduction ? "" : " 'unsafe-eval'"}`,
        "style-src 'self' 'unsafe-inline'",
        // Only the origins the app renders images from: itself and the API origin
        // (every `<img>` goes through `imageReadUrl`). A blanket `https:` would be an
        // exfiltration channel for an injected script (`new Image().src = …`).
        `img-src 'self' data: blob: ${apiOrigin}`.trim(),
        "font-src 'self' data:",
        `connect-src 'self' ${apiOrigin}`.trim(),
        "media-src 'self' data: blob:",
        "worker-src 'self' blob:",
        "manifest-src 'self'",
        "object-src 'none'",
        "frame-ancestors 'none'",
        "form-action 'self'",
        "base-uri 'self'",
        "upgrade-insecure-requests"
    ].join("; ");
}
}),
"[project]/src/context/shared/dev-tools/domain/devToolRoutes.ts [middleware] (ecmascript)", ((__turbopack_context__) => {
"use strict";

__turbopack_context__.s([
    "DEV_TOOL_ROUTE_PREFIXES",
    ()=>DEV_TOOL_ROUTE_PREFIXES,
    "isDevToolRoute",
    ()=>isDevToolRoute
]);
var __TURBOPACK__imported__module__$5b$project$5d2f$src$2f$context$2f$shared$2f$routing$2f$domain$2f$Routes$2e$ts__$5b$middleware$5d$__$28$ecmascript$29$__ = __turbopack_context__.i("[project]/src/context/shared/routing/domain/Routes.ts [middleware] (ecmascript)");
;
const DEV_TOOL_ROUTE_PREFIXES = [
    __TURBOPACK__imported__module__$5b$project$5d2f$src$2f$context$2f$shared$2f$routing$2f$domain$2f$Routes$2e$ts__$5b$middleware$5d$__$28$ecmascript$29$__["Routes"].DEV_TOOLS,
    "/dev-throw"
];
function isDevToolRoute(pathname) {
    return DEV_TOOL_ROUTE_PREFIXES.some((prefix)=>pathname === prefix || pathname.startsWith(`${prefix}/`));
}
}),
"[project]/src/context/shared/dev-tools/domain/isDevToolsAvailable.ts [middleware] (ecmascript)", ((__turbopack_context__) => {
"use strict";

__turbopack_context__.s([
    "isDevToolsAvailable",
    ()=>isDevToolsAvailable
]);
var __TURBOPACK__imported__module__$5b$project$5d2f$src$2f$context$2f$shared$2f$environment$2f$domain$2f$NodeEnv$2e$ts__$5b$middleware$5d$__$28$ecmascript$29$__ = __turbopack_context__.i("[project]/src/context/shared/environment/domain/NodeEnv.ts [middleware] (ecmascript)");
;
const isDevToolsAvailable = ()=>("TURBOPACK compile-time value", "development") !== __TURBOPACK__imported__module__$5b$project$5d2f$src$2f$context$2f$shared$2f$environment$2f$domain$2f$NodeEnv$2e$ts__$5b$middleware$5d$__$28$ecmascript$29$__["NodeEnv"].PRODUCTION;
}),
"[project]/src/context/shared/environment/domain/NodeEnv.ts [middleware] (ecmascript)", ((__turbopack_context__) => {
"use strict";

/**
 * Centralised `process.env.NODE_ENV` values for the PWA. The literal strings
 * `"development"`, `"production"` and `"test"` are spelled here once so call
 * sites compare against {@link NodeEnv.DEVELOPMENT} rather than a free-form
 * literal — typos are caught at compile time and refactors stay safe.
 *
 * The matching TypeScript type is derived via
 * `(typeof NodeEnv)[keyof typeof NodeEnv]` so adding / renaming a value
 * forces every call site to update.
 */ __turbopack_context__.s([
    "NodeEnv",
    ()=>NodeEnv
]);
const NodeEnv = {
    DEVELOPMENT: "development",
    PRODUCTION: "production",
    TEST: "test"
};
}),
"[project]/src/context/shared/http-client/domain/HttpStatus.ts [middleware] (ecmascript)", ((__turbopack_context__) => {
"use strict";

/**
 * Centralised HTTP status codes for the PWA. They replace number literals
 * scattered across components / hooks / use cases.
 *
 * Only the codes the codebase actually compares against live here — add
 * new entries when a new branch lands, but do NOT mirror the entire RFC
 * 9110 table. Keeping the surface tight makes "is this status meaningful
 * to the UI?" a tractable question at review time.
 *
 * The matching TypeScript type is derived via
 * `(typeof HttpStatus)[keyof typeof HttpStatus]` so adding / renaming a
 * value forces every call site to update.
 */ __turbopack_context__.s([
    "HttpStatus",
    ()=>HttpStatus
]);
const HttpStatus = {
    /** 200 — successful GET / PUT response. */ OK: 200,
    /** 201 — successful POST / resource creation. */ CREATED: 201,
    /** 204 — successful response with no content body (DELETE, etc.). */ NO_CONTENT: 204,
    /** 400 — malformed request. */ BAD_REQUEST: 400,
    /** 401 — missing / invalid credentials. */ UNAUTHORIZED: 401,
    /** 403 — authenticated but not allowed. */ FORBIDDEN: 403,
    /** 404 — resource does not exist. */ NOT_FOUND: 404,
    /** 408 — the server stopped waiting for a request body that stalled. */ REQUEST_TIMEOUT: 408,
    /** 409 — concurrent edit / unique-constraint violation. */ CONFLICT: 409,
    /** 411 — the request declared no usable `Content-Length`. */ LENGTH_REQUIRED: 411,
    /** 413 — the request body is over the endpoint's bound. */ CONTENT_TOO_LARGE: 413,
    /** 415 — the request body's format is not one the endpoint accepts. */ UNSUPPORTED_MEDIA_TYPE: 415,
    /** 422 — semantic validation failure (per-field violations). */ UNPROCESSABLE_ENTITY: 422,
    /** 429 — request rate-limited; client should back off. */ TOO_MANY_REQUESTS: 429,
    /** 500 — generic server error. */ INTERNAL_SERVER_ERROR: 500,
    /** 501 — the operation is not implemented / not supported. */ NOT_IMPLEMENTED: 501,
    /** 502 — upstream gateway error. */ BAD_GATEWAY: 502,
    /** 503 — service unavailable. */ SERVICE_UNAVAILABLE: 503,
    /** 504 — upstream gateway timed out. */ GATEWAY_TIMEOUT: 504
};
}),
"[project]/src/context/shared/rate-limit/domain/FixedWindowRateLimiter.ts [middleware] (ecmascript)", ((__turbopack_context__) => {
"use strict";

/**
 * The outcome of a single rate-limit check.
 */ __turbopack_context__.s([
    "FixedWindowRateLimiter",
    ()=>FixedWindowRateLimiter
]);
const ALLOWED = {
    allowed: true,
    retryAfterSeconds: 0
};
class FixedWindowRateLimiter {
    limit;
    windowMs;
    maxTrackedKeys;
    windows;
    constructor(limit, windowMs, maxTrackedKeys){
        this.limit = limit;
        this.windowMs = windowMs;
        this.maxTrackedKeys = maxTrackedKeys;
        this.windows = new Map();
        if (!Number.isInteger(limit) || limit <= 0) {
            throw new RangeError(`FixedWindowRateLimiter limit must be a positive integer, got ${limit}`);
        }
        if (windowMs <= 0) {
            throw new RangeError(`FixedWindowRateLimiter windowMs must be > 0, got ${windowMs}`);
        }
        if (!Number.isInteger(maxTrackedKeys) || maxTrackedKeys <= 0) {
            throw new RangeError(`FixedWindowRateLimiter maxTrackedKeys must be a positive integer, got ${maxTrackedKeys}`);
        }
    }
    check(key, now) {
        const current = this.windows.get(key);
        if (current === undefined || !this.isWithinWindow(current, now)) {
            // A new key may grow the map; an expired key reuses its slot in place.
            if (current === undefined) {
                this.evictForNewKey(now);
            }
            this.windows.set(key, {
                count: 1,
                windowStart: now
            });
            return ALLOWED;
        }
        current.count += 1;
        if (current.count <= this.limit) {
            return ALLOWED;
        }
        const remainingMs = this.windowMs - (now - current.windowStart);
        return {
            allowed: false,
            retryAfterSeconds: Math.max(1, Math.ceil(remainingMs / 1000))
        };
    }
    isWithinWindow(state, now) {
        const elapsed = now - state.windowStart;
        // `elapsed >= 0` treats a backward clock step as a fresh window.
        return elapsed >= 0 && elapsed < this.windowMs;
    }
    evictForNewKey(now) {
        if (this.windows.size < this.maxTrackedKeys) {
            return;
        }
        for (const [key, state] of this.windows){
            if (!this.isWithinWindow(state, now)) {
                this.windows.delete(key);
            }
        }
        if (this.windows.size < this.maxTrackedKeys) {
            return;
        }
        let soonestKey;
        let soonestStart = Number.POSITIVE_INFINITY;
        for (const [key, state] of this.windows){
            if (state.windowStart < soonestStart) {
                soonestStart = state.windowStart;
                soonestKey = key;
            }
        }
        if (soonestKey !== undefined) {
            this.windows.delete(soonestKey);
        }
    }
}
}),
"[project]/src/context/shared/rate-limit/infrastructure/monitoringTunnelRateLimiter.ts [middleware] (ecmascript)", ((__turbopack_context__) => {
"use strict";

__turbopack_context__.s([
    "MONITORING_TUNNEL_RATE_LIMIT",
    ()=>MONITORING_TUNNEL_RATE_LIMIT,
    "evaluateMonitoringTunnelRequest",
    ()=>evaluateMonitoringTunnelRequest,
    "resolveClientKey",
    ()=>resolveClientKey
]);
var __TURBOPACK__imported__module__$5b$project$5d2f$src$2f$context$2f$shared$2f$rate$2d$limit$2f$domain$2f$FixedWindowRateLimiter$2e$ts__$5b$middleware$5d$__$28$ecmascript$29$__ = __turbopack_context__.i("[project]/src/context/shared/rate-limit/domain/FixedWindowRateLimiter.ts [middleware] (ecmascript)");
;
const MONITORING_TUNNEL_RATE_LIMIT = {
    limit: 60,
    windowMs: 60_000,
    /** Caps the per-IP map under a distributed / rotating-source flood. */ maxTrackedKeys: 10_000
};
/** Shared bucket for requests arriving without a usable client IP. */ const UNKNOWN_CLIENT_KEY = "unknown";
const limiter = new __TURBOPACK__imported__module__$5b$project$5d2f$src$2f$context$2f$shared$2f$rate$2d$limit$2f$domain$2f$FixedWindowRateLimiter$2e$ts__$5b$middleware$5d$__$28$ecmascript$29$__["FixedWindowRateLimiter"](MONITORING_TUNNEL_RATE_LIMIT.limit, MONITORING_TUNNEL_RATE_LIMIT.windowMs, MONITORING_TUNNEL_RATE_LIMIT.maxTrackedKeys);
function resolveClientKey(forwardedFor) {
    if (!forwardedFor) {
        return UNKNOWN_CLIENT_KEY;
    }
    const hops = forwardedFor.split(",");
    const rightmost = hops.at(-1)?.trim();
    if (rightmost) {
        return rightmost;
    }
    return UNKNOWN_CLIENT_KEY;
}
function evaluateMonitoringTunnelRequest(forwardedFor, now = Date.now()) {
    return limiter.check(resolveClientKey(forwardedFor), now);
}
}),
"[project]/src/context/shared/routing/domain/Routes.ts [middleware] (ecmascript)", ((__turbopack_context__) => {
"use strict";

/**
 * Top-level route paths for the PWA. They replace `"/"` / `"/backoffice"`
 * literals in shared infrastructure code (error pages, navigation guards,
 * fallbacks) so renames stay grep-able and typos surface at compile time.
 *
 * Only top-level entry points belong here — entity-scoped paths
 * (`/backoffice/banks/${id}`) live next to the use case that builds them.
 *
 * The matching TypeScript type is derived via
 * `(typeof Routes)[keyof typeof Routes]` so adding / renaming a value
 * forces every call site to update.
 */ __turbopack_context__.s([
    "Routes",
    ()=>Routes
]);
const Routes = {
    /** Public landing page. */ HOME: "/",
    /** Public login page. */ LOGIN: "/login",
    /** Public forgot-password page. */ FORGOT_PASSWORD: "/forgot-password",
    /** Public reset-password page. */ RESET_PASSWORD: "/reset-password",
    /** Public accept-invitation page — sets the credential that activates an invited account. */ ACCEPT_INVITATION: "/accept-invitation",
    /**
   * Public account-recovery page — the holder types in the standby secret they minted, and a
   * successful redemption signs them in. The secret is never carried here in the URL.
   */ RECOVERY: "/recovery",
    /** Authenticated BackOffice root — every `/backoffice/*` path lives under this prefix. */ BACKOFFICE: "/backoffice",
    /**
   * The signed-in user's own account view. A top-level entry point in its own
   * right: the sidebar Account group, the top-bar account menu and the page
   * itself all address it, so the literal must not drift between them.
   */ PROFILE: "/backoffice/profile",
    /**
   * Public "Service unavailable" page. Where a guarded route goes when the server — or a gateway in
   * front of it — answers that it cannot resolve the session (502/503/504) — distinct from
   * {@link LOGIN}, which the same outage would refuse.
   */ MAINTENANCE: "/maintenance",
    /** Public service status page (Atlassian-style). Unauthenticated, like {@link HOME}. */ STATUS: "/status",
    /**
   * Dev / QA tools hub. Cross-referenced from the frontoffice navbar
   * and the backoffice sidebar (and from inside the dev-tools module
   * itself) so the literal `/dev-tools` doesn't drift across files.
   * The route is gated behind `isDevToolsAvailable()` and short-
   * circuited by the proxy in production.
   */ DEV_TOOLS: "/backoffice/dev-tools"
};
}),
"[project]/src/proxy.ts [middleware] (ecmascript)", ((__turbopack_context__) => {
"use strict";

__turbopack_context__.s([
    "config",
    ()=>config,
    "proxy",
    ()=>proxy
]);
var __TURBOPACK__imported__module__$5b$project$5d2f$node_modules$2f$next$2f$server$2e$js__$5b$middleware$5d$__$28$ecmascript$29$__ = __turbopack_context__.i("[project]/node_modules/next/server.js [middleware] (ecmascript)");
var __TURBOPACK__imported__module__$5b$project$5d2f$src$2f$context$2f$shared$2f$dev$2d$tools$2f$domain$2f$devToolRoutes$2e$ts__$5b$middleware$5d$__$28$ecmascript$29$__ = __turbopack_context__.i("[project]/src/context/shared/dev-tools/domain/devToolRoutes.ts [middleware] (ecmascript)");
var __TURBOPACK__imported__module__$5b$project$5d2f$src$2f$context$2f$shared$2f$dev$2d$tools$2f$domain$2f$isDevToolsAvailable$2e$ts__$5b$middleware$5d$__$28$ecmascript$29$__ = __turbopack_context__.i("[project]/src/context/shared/dev-tools/domain/isDevToolsAvailable.ts [middleware] (ecmascript)");
var __TURBOPACK__imported__module__$5b$project$5d2f$src$2f$context$2f$shared$2f$http$2d$client$2f$domain$2f$HttpStatus$2e$ts__$5b$middleware$5d$__$28$ecmascript$29$__ = __turbopack_context__.i("[project]/src/context/shared/http-client/domain/HttpStatus.ts [middleware] (ecmascript)");
var __TURBOPACK__imported__module__$5b$project$5d2f$src$2f$context$2f$shared$2f$content$2d$security$2d$policy$2f$domain$2f$contentSecurityPolicy$2e$ts__$5b$middleware$5d$__$28$ecmascript$29$__ = __turbopack_context__.i("[project]/src/context/shared/content-security-policy/domain/contentSecurityPolicy.ts [middleware] (ecmascript)");
var __TURBOPACK__imported__module__$5b$project$5d2f$src$2f$context$2f$shared$2f$environment$2f$domain$2f$NodeEnv$2e$ts__$5b$middleware$5d$__$28$ecmascript$29$__ = __turbopack_context__.i("[project]/src/context/shared/environment/domain/NodeEnv.ts [middleware] (ecmascript)");
var __TURBOPACK__imported__module__$5b$project$5d2f$src$2f$context$2f$shared$2f$rate$2d$limit$2f$infrastructure$2f$monitoringTunnelRateLimiter$2e$ts__$5b$middleware$5d$__$28$ecmascript$29$__ = __turbopack_context__.i("[project]/src/context/shared/rate-limit/infrastructure/monitoringTunnelRateLimiter.ts [middleware] (ecmascript)");
;
;
;
;
;
;
;
/**
 * Next 16 request proxy (the special file Next runs before the page / route
 * handler). It carries three unrelated edge concerns that both have to run early:
 *
 * 1. **`/monitoring` tunnel rate limit.** The public Sentry tunnel
 *    (`tunnelRoute` in `next.config.ts`) relays anonymous browser POSTs to
 *    Sentry ingest. A per-IP cap (see `monitoringTunnelRateLimiter`) bounds how
 *    fast one source can spray events and burn the Sentry quota; over-limit
 *    POSTs get a `429` with `Retry-After` and never reach the relay. Sentry's
 *    server-side limits remain the second line of defence.
 *
 * 2. **Per-request CSP nonce.** Every page request gets a fresh nonce; the policy
 *    (`buildContentSecurityPolicy`) goes on the REQUEST headers, which is where Next
 *    reads the nonce it stamps onto its own scripts, and on the RESPONSE. The nonce
 *    also travels in `x-nonce` for the root layout (next-themes' inline script).
 *    `next.config.ts` deliberately sets no CSP: a second header would be intersected
 *    with this one. Pages must render per request for this to work (the layout reads
 *    `headers()`), which is the price of dropping `'unsafe-inline'` from `script-src`.
 *
 * 3. **Dev-tools production short-circuit.** In production every dev / QA route
 *    (`/backoffice/dev-tools` and its nested tools, plus the `/dev-throw`
 *    fixture) is rewritten to a guaranteed-unmatched URL before the page handler
 *    runs, so Next renders the branded `app/not-found.tsx` (HTTP 404). This is
 *    defence in depth on top of the page-level `notFound()` guards: if a future
 *    page drops its `isDevToolsAvailable()` check, the surface still 404s. In
 *    development / test it is a pure pass-through, so HMR and the `/dev-throw`
 *    Playwright fixture are unaffected.
 *
 * The `config.matcher` literal MUST be hardcoded — Turbopack only accepts static
 * strings here, so we can't derive it from `DEV_TOOL_ROUTE_PREFIXES`. The parity
 * between this matcher and the domain prefix list is locked by
 * `tests/proxy.test.ts`.
 */ const MONITORING_TUNNEL_PREFIX = "/monitoring";
/** Whether the request is an inbound Sentry tunnel POST (envelope relay). */ function isMonitoringTunnelPost(request) {
    if (request.method !== "POST") {
        return false;
    }
    const { pathname } = request.nextUrl;
    return pathname === MONITORING_TUNNEL_PREFIX || pathname.startsWith(`${MONITORING_TUNNEL_PREFIX}/`);
}
/**
 * `NextResponse.next()` / `rewrite()` that carries the nonce policy on both the
 * forwarded request (read by Next while rendering) and the response (enforced by
 * the browser).
 */ function withContentSecurityPolicy(request, respond) {
    const nonce = (0, __TURBOPACK__imported__module__$5b$project$5d2f$src$2f$context$2f$shared$2f$content$2d$security$2d$policy$2f$domain$2f$contentSecurityPolicy$2e$ts__$5b$middleware$5d$__$28$ecmascript$29$__["mintNonce"])();
    const policy = (0, __TURBOPACK__imported__module__$5b$project$5d2f$src$2f$context$2f$shared$2f$content$2d$security$2d$policy$2f$domain$2f$contentSecurityPolicy$2e$ts__$5b$middleware$5d$__$28$ecmascript$29$__["buildContentSecurityPolicy"])({
        nonce,
        isProduction: ("TURBOPACK compile-time value", "development") === __TURBOPACK__imported__module__$5b$project$5d2f$src$2f$context$2f$shared$2f$environment$2f$domain$2f$NodeEnv$2e$ts__$5b$middleware$5d$__$28$ecmascript$29$__["NodeEnv"].PRODUCTION,
        apiOrigin: (0, __TURBOPACK__imported__module__$5b$project$5d2f$src$2f$context$2f$shared$2f$content$2d$security$2d$policy$2f$domain$2f$contentSecurityPolicy$2e$ts__$5b$middleware$5d$__$28$ecmascript$29$__["apiOriginFrom"])(("TURBOPACK compile-time value", "http://localhost:3911"))
    });
    const requestHeaders = new Headers(request.headers);
    requestHeaders.set("x-nonce", nonce);
    requestHeaders.set("Content-Security-Policy", policy);
    const response = respond({
        request: {
            headers: requestHeaders
        }
    });
    response.headers.set("Content-Security-Policy", policy);
    return response;
}
function proxy(request) {
    if (isMonitoringTunnelPost(request)) {
        const decision = (0, __TURBOPACK__imported__module__$5b$project$5d2f$src$2f$context$2f$shared$2f$rate$2d$limit$2f$infrastructure$2f$monitoringTunnelRateLimiter$2e$ts__$5b$middleware$5d$__$28$ecmascript$29$__["evaluateMonitoringTunnelRequest"])(request.headers.get("x-forwarded-for"));
        if (!decision.allowed) {
            return new __TURBOPACK__imported__module__$5b$project$5d2f$node_modules$2f$next$2f$server$2e$js__$5b$middleware$5d$__$28$ecmascript$29$__["NextResponse"](null, {
                status: __TURBOPACK__imported__module__$5b$project$5d2f$src$2f$context$2f$shared$2f$http$2d$client$2f$domain$2f$HttpStatus$2e$ts__$5b$middleware$5d$__$28$ecmascript$29$__["HttpStatus"].TOO_MANY_REQUESTS,
                headers: {
                    "Retry-After": String(decision.retryAfterSeconds)
                }
            });
        }
        return __TURBOPACK__imported__module__$5b$project$5d2f$node_modules$2f$next$2f$server$2e$js__$5b$middleware$5d$__$28$ecmascript$29$__["NextResponse"].next();
    }
    if ((0, __TURBOPACK__imported__module__$5b$project$5d2f$src$2f$context$2f$shared$2f$dev$2d$tools$2f$domain$2f$isDevToolsAvailable$2e$ts__$5b$middleware$5d$__$28$ecmascript$29$__["isDevToolsAvailable"])() || !(0, __TURBOPACK__imported__module__$5b$project$5d2f$src$2f$context$2f$shared$2f$dev$2d$tools$2f$domain$2f$devToolRoutes$2e$ts__$5b$middleware$5d$__$28$ecmascript$29$__["isDevToolRoute"])(request.nextUrl.pathname)) {
        return withContentSecurityPolicy(request, (init)=>__TURBOPACK__imported__module__$5b$project$5d2f$node_modules$2f$next$2f$server$2e$js__$5b$middleware$5d$__$28$ecmascript$29$__["NextResponse"].next(init));
    }
    // Rewrite to a guaranteed-unmatched URL so Next's standard 404
    // handling kicks in and renders the branded `not-found.tsx`.
    const rewriteTarget = new URL("/__erpify-dev-tools-disabled__", request.nextUrl.origin);
    return withContentSecurityPolicy(request, (init)=>__TURBOPACK__imported__module__$5b$project$5d2f$node_modules$2f$next$2f$server$2e$js__$5b$middleware$5d$__$28$ecmascript$29$__["NextResponse"].rewrite(rewriteTarget, init));
}
const config = {
    matcher: [
        "/((?!api|_next/static|_next/image|favicon.ico).*)"
    ]
};
}),
];

//# sourceMappingURL=%5Broot-of-the-server%5D__00bf72nl87p2t._.js.map