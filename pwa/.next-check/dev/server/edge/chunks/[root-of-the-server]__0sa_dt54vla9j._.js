(globalThis["TURBOPACK"] || (globalThis["TURBOPACK"] = [])).push(["chunks/[root-of-the-server]__0sa_dt54vla9j._.js",
"[externals]/node:async_hooks [external] (node:async_hooks, cjs)", ((__turbopack_context__, module, exports) => {

var mod = __turbopack_context__.x("node:async_hooks", () => require("node:async_hooks"));

module.exports = mod;
}),
"[project]/instrumentation.ts [instrumentation-edge] (ecmascript)", ((__turbopack_context__) => {
"use strict";

__turbopack_context__.s([
    "onRequestError",
    ()=>onRequestError,
    "register",
    ()=>register
]);
var __TURBOPACK__imported__module__$5b$project$5d2f$node_modules$2f40$sentry$2f$nextjs$2f$build$2f$esm$2f$common$2f$captureRequestError$2e$js__$5b$instrumentation$2d$edge$5d$__$28$ecmascript$29$__ = __turbopack_context__.i("[project]/node_modules/@sentry/nextjs/build/esm/common/captureRequestError.js [instrumentation-edge] (ecmascript)");
globalThis["_sentryTurbopack"] = true;
globalThis["_sentryRelease"] = "fe2b876e72eab00524adcf78be4339d76e305864";
globalThis["_sentryRewriteFramesDistDir"] = ".next-check";
globalThis["__SENTRY_SERVER_MODULES__"] = {
    "@base-ui/react": "^1.9.0",
    "@hookform/resolvers": "^7.0.20",
    "@sentry/nextjs": "^11.16.0",
    "autoprefixer": "^10.6.1",
    "class-variance-authority": "^0.7.1",
    "clsx": "^2.1.1",
    "date-fns": "^4.4.0",
    "inversify": "^8.3.1",
    "lucide-react": "^1.92.0",
    "next": "^16.4.5",
    "next-intl": "4.17.5",
    "next-themes": "^0.4.6",
    "postcss": "^8.5.33",
    "react": "^19.3.1",
    "react-dom": "^19.3.1",
    "react-hook-form": "^7.92.0",
    "reflect-metadata": "^0.2.2",
    "sonner": "^2.0.8",
    "tailwind-merge": "^3.7.1",
    "uuid": "^14.0.3",
    "zod": "^4.6.7",
    "@eslint/compat": "^2.1.1",
    "@formatjs/icu-messageformat-parser": "3.5.23",
    "@next/eslint-plugin-next": "^16.4.6",
    "@playwright/test": "^1.65.1",
    "@tailwindcss/postcss": "^4.3.5",
    "@testing-library/jest-dom": "^8.0.0",
    "@testing-library/react": "^16.3.3",
    "@types/node": "^26",
    "@types/react": "^19",
    "@types/react-dom": "^19",
    "@typescript-eslint/eslint-plugin": "^8.74.0",
    "@typescript-eslint/parser": "^8.72.1",
    "@vitejs/plugin-react": "^6.3.0",
    "@vitest/coverage-v8": "^5.1.1",
    "dependency-cruiser": "^18.9.0",
    "eslint": "^10.15.0",
    "eslint-config-prettier": "^10.2.0",
    "eslint-plugin-jsx-a11y": "^6.10.2",
    "eslint-plugin-prettier": "^5.5.7",
    "eslint-plugin-react": "^7.37.5",
    "eslint-plugin-react-hooks": "^7.1.1",
    "jsdom": "^31.3.0",
    "prettier": "^3.10.1",
    "shadcn": "^4.23.1",
    "tailwindcss": "^4.3.5",
    "tw-animate-css": "^1.4.0",
    "typescript": "^6.0.3",
    "vitest": "^5.1.2"
};
globalThis["_sentryTunnelRoute"] = "/monitoring";
globalThis["_sentryNextJsVersion"] = "16.4.6";
;
async function register() {
    if ("TURBOPACK compile-time falsy", 0) //TURBOPACK unreachable
    ;
    if ("TURBOPACK compile-time truthy", 1) {
        await Promise.resolve().then(()=>__turbopack_context__.i("[project]/sentry.edge.config.ts [instrumentation-edge] (ecmascript)"));
    }
}
const onRequestError = __TURBOPACK__imported__module__$5b$project$5d2f$node_modules$2f40$sentry$2f$nextjs$2f$build$2f$esm$2f$common$2f$captureRequestError$2e$js__$5b$instrumentation$2d$edge$5d$__$28$ecmascript$29$__["captureRequestError"];
}),
"[project]/sentry.edge.config.ts [instrumentation-edge] (ecmascript)", ((__turbopack_context__) => {
"use strict";

__turbopack_context__.s([]);
var __TURBOPACK__imported__module__$5b$project$5d2f$node_modules$2f40$sentry$2f$nextjs$2f$build$2f$esm$2f$edge$2f$index$2e$js__$5b$instrumentation$2d$edge$5d$__$28$ecmascript$29$__$3c$locals$3e$__ = __turbopack_context__.i("[project]/node_modules/@sentry/nextjs/build/esm/edge/index.js [instrumentation-edge] (ecmascript) <locals>");
var __TURBOPACK__imported__module__$5b$project$5d2f$src$2f$context$2f$shared$2f$observability$2f$infrastructure$2f$sentryInitOptions$2e$ts__$5b$instrumentation$2d$edge$5d$__$28$ecmascript$29$__ = __turbopack_context__.i("[project]/src/context/shared/observability/infrastructure/sentryInitOptions.ts [instrumentation-edge] (ecmascript)");
;
;
// Edge runtime Sentry init (proxy.ts / edge route handlers). Imported by
// instrumentation.ts#register(). Inert when no DSN is configured.
const options = (0, __TURBOPACK__imported__module__$5b$project$5d2f$src$2f$context$2f$shared$2f$observability$2f$infrastructure$2f$sentryInitOptions$2e$ts__$5b$instrumentation$2d$edge$5d$__$28$ecmascript$29$__["sentryInitOptions"])();
if (options) {
    __TURBOPACK__imported__module__$5b$project$5d2f$node_modules$2f40$sentry$2f$nextjs$2f$build$2f$esm$2f$edge$2f$index$2e$js__$5b$instrumentation$2d$edge$5d$__$28$ecmascript$29$__$3c$locals$3e$__["init"](options);
}
}),
"[project]/src/context/shared/environment/domain/AppEnv.ts [instrumentation-edge] (ecmascript)", ((__turbopack_context__) => {
"use strict";

/**
 * Deployment environment values for the PWA, surfaced to the browser via the
 * public build-time `NEXT_PUBLIC_APP_ENV` var. Distinct from {@link NodeEnv}
 * (which collapses staging into "production"): `NODE_ENV` is always
 * `production` in the built image, so it cannot tell staging from prod. Spelled
 * once here so call sites compare against the const, never a raw literal.
 */ __turbopack_context__.s([
    "AppEnv",
    ()=>AppEnv
]);
const AppEnv = {
    DEVELOPMENT: "dev",
    STAGING: "staging",
    PRODUCTION: "prod"
};
}),
"[project]/src/context/shared/observability/domain/redaction.ts [instrumentation-edge] (ecmascript)", ((__turbopack_context__) => {
"use strict";

/**
 * Exact-key, case-insensitive denylist of sensitive field names, stripped from
 * any structured value before it leaves the client/server for an external sink
 * (Sentry today, Datadog later). Mirrors the API's `RedactionDenylist`
 * (`api/src/Shared/ErrorContract/Application/RedactionDenylist.php`) so the
 * front-end scrub keeps parity with the RFC 9457 / Sentry `before_send`
 * redaction on the back-end. Strip semantics match the API for STRUCTURED
 * values: a denylisted key is REMOVED, not replaced with a sentinel — the mere
 * presence of a `password` key is a signal.
 *
 * A query string is not a structured value and does not follow that rule: there
 * the key stays and the value becomes {@link REDACTION_SENTINEL}, because a
 * URL's diagnostic worth is its shape. Both sides agree on this too.
 *
 * Extending the list here should be mirrored in the API enum (and vice-versa).
 */ __turbopack_context__.s([
    "CURSOR_KEYS",
    ()=>CURSOR_KEYS,
    "IDENTITY_AXES",
    ()=>IDENTITY_AXES,
    "QUERY_KEYS",
    ()=>QUERY_KEYS,
    "REDACTION_DENYLIST",
    ()=>REDACTION_DENYLIST,
    "REDACTION_SENTINEL",
    ()=>REDACTION_SENTINEL,
    "decodeUntilQuerySurfaces",
    ()=>decodeUntilQuerySurfaces,
    "isDenylistedKey",
    ()=>isDenylistedKey,
    "isIdentityAxisKey",
    ()=>isIdentityAxisKey,
    "scrubDeep",
    ()=>scrubDeep,
    "withholdsWholeQuery",
    ()=>withholdsWholeQuery
]);
const REDACTION_DENYLIST = [
    "password",
    "token",
    "secret",
    "authorization",
    "cookie",
    "ssn",
    "iban",
    "email",
    "phone_number",
    "address"
];
/** True when a key name contains a denylisted substring (case-insensitive ASCII). */ const NORMALIZED_DENYLIST = REDACTION_DENYLIST.map((d)=>d.toLowerCase());
/**
 * Whitespace and control bytes, which pad a parameter name without changing what it names. `\s` alone is
 * not enough: it does not cover NUL, and NUL is exactly the byte that walks `actorId%00` past a whole
 * match. The control ranges deliberately skip `\u0009`-`\u000D`, which `\s` already carries; naming them
 * twice would widen nothing.
 *
 * Mirrors the API's `RequestUriRedaction::PADDING_BYTES` from the opposite direction: there PCRE's `\s` is
 * ASCII-only so the Unicode separators must be named, while JS's `\s` already holds `\u00A0`, the
 * `\u2000`-`\u200A` block and the BOM.
 */ const PADDING_BYTES = /[\s\u0000-\u0008\u000E-\u001F\u007F]+/g;
/**
 * Bounds the decode loop below, so a key of stacked `%25`s cannot spin it. Mirrors the API's
 * `RequestUriRedaction::MAX_DECODE_PASSES`, because a spelling one side unwraps and the other does not is
 * an identifier that reaches one sink after being kept out of the other.
 */ const MAX_DECODE_PASSES = 4;
/**
 * A key reduced to what it actually names, so padding and encoding cannot walk it past an exact match.
 *
 * `URLSearchParams` decodes exactly once, which is one level short of the API: a caller who writes
 * `filters%255B0%255D%255Bvalue%255D` hands this a key still spelling `filters%5B0%5D%5Bvalue%5D`, and the
 * pattern matches neither. The sink records what the caller sent, not what our own UI meant to send.
 */ function reduceKey(key) {
    let candidate = key.toLowerCase().replace(PADDING_BYTES, "");
    for(let pass = 0; pass < MAX_DECODE_PASSES; pass += 1){
        let decoded;
        try {
            decoded = decodeURIComponent(candidate);
        } catch  {
            // A malformed escape (`%`, `%zz`) is left as the literal bytes the caller sent, exactly as the API's
            // urldecode does — matching stays on what is already reduced rather than throwing at the sink.
            return candidate;
        }
        const reduced = decoded.toLowerCase().replace(PADDING_BYTES, "");
        if (reduced === candidate) {
            return candidate;
        }
        candidate = reduced;
    }
    return candidate;
}
function decodeUntilQuerySurfaces(value) {
    let candidate = value;
    for(let pass = 0; pass < MAX_DECODE_PASSES; pass += 1){
        if (candidate.includes("?")) {
            return candidate;
        }
        let decoded;
        try {
            decoded = decodeURIComponent(candidate);
        } catch  {
            return value;
        }
        if (decoded === candidate) {
            return value;
        }
        candidate = decoded;
    }
    return candidate.includes("?") ? candidate : value;
}
function isDenylistedKey(key) {
    const reduced = reduceKey(key);
    return NORMALIZED_DENYLIST.some((denied)=>reduced.includes(denied));
}
const IDENTITY_AXES = [
    "actorid",
    "resourceid",
    "correlationid"
];
/**
 * The same tuple widened for lookup, so an arbitrary key can be tested against it: `as const` makes
 * IDENTITY_AXES a tuple of literals, which admits no `string` argument. Widened `readonly` and not copied —
 * the axes are already lower-case, so there is nothing to normalise, and the immutability the `as const`
 * buys is worth keeping. Unlike the substring denylist above, an axis is matched WHOLE.
 */ const IDENTITY_AXIS_KEYS = IDENTITY_AXES;
/**
 * The value axis of the positional search grammar. Index and array suffix are both permissive: the wire
 * spells the suffix `[]`, `[0]` or `[12]` depending on whether the caller used `http_build_query`, axios or
 * jQuery, and an event is a place where over-matching is the safe direction to be wrong in.
 */ const SEARCH_VALUE_KEY = /^filters\[-?\d*\]\[value\](\[-?\d*\])?$/;
const REDACTION_SENTINEL = "REDACTED";
const QUERY_KEYS = [
    "filename"
];
const QUERY_KEY_FRAGMENTS = QUERY_KEYS;
const CURSOR_KEYS = [
    "after",
    "before"
];
const CURSOR_KEY_NAMES = CURSOR_KEYS;
/**
 * Any run of bracketed sub-keys closing a parameter name (`[]`, `[0]`, `[a][b]`): a cursor spelled as an array
 * fails the API's mapping, and a failed request is the one whose URL is reported. Mirrors
 * `RequestUriRedaction::ARRAY_SUFFIX`.
 */ const ARRAY_SUFFIX = /(?:\[[^\]]*\])+$/;
/**
 * The path of the evidence PUT, on which the whole query is withheld rather than matched pair by pair: a
 * misspelt key the API ignores still travels in the URL. Admits the front controller's `/index.php` spelling.
 * Mirrors `RequestUriRedaction::WHOLE_QUERY_PATH`.
 */ const WHOLE_QUERY_PATH = /(?:^|\/\/[^/]*)(?:\/index\.php)?\/api\/v1\/documents\/uploads\/[^/]+\/content\/?$/i;
/**
 * PHP's `rawurldecode()`: every valid `%XX` triplet decoded to its byte (as one code unit), anything else kept as
 * written. `decodeURIComponent` throws on a triplet that is not UTF-8 (`%E0`) and so cannot decode the rest, where
 * the API, and the router, decode the valid ones and go on.
 */ function rawUrlDecode(value) {
    return value.replace(/%([0-9A-Fa-f]{2})/g, (_triplet, hex)=>String.fromCodePoint(Number.parseInt(hex, 16)));
}
function withholdsWholeQuery(path) {
    let candidate = path;
    for(let pass = 0; pass <= MAX_DECODE_PASSES; pass += 1){
        if (WHOLE_QUERY_PATH.test(candidate)) {
            return true;
        }
        const decoded = rawUrlDecode(candidate);
        if (decoded === candidate) {
            return false;
        }
        candidate = decoded;
    }
    return false;
}
function isIdentityAxisKey(key) {
    const reduced = reduceKey(key);
    return IDENTITY_AXIS_KEYS.includes(reduced) || CURSOR_KEY_NAMES.includes(reduced.replace(ARRAY_SUFFIX, "")) || SEARCH_VALUE_KEY.test(reduced) || QUERY_KEY_FRAGMENTS.some((fragment)=>reduced.includes(fragment));
}
/** Bounds recursion against pathological / cyclic structures. */ const MAX_DEPTH = 8;
/** Bounds the total work per scrub to prevent blocking the main thread. */ const MAX_NODES = 1000;
function scrubDeep(value, depth = 0, state) {
    const actualState = state ?? {
        nodes: 0
    };
    actualState.nodes += 1;
    if (value === null || typeof value !== "object") {
        return value;
    }
    // At the depth or node cap, return a sentinel rather than the raw object:
    // returning the value verbatim would let a denylisted key sitting past the
    // limit ride out unscrubbed, breaking the strip guarantee.
    if (depth >= MAX_DEPTH || actualState.nodes >= MAX_NODES) {
        return "[depth-limited]";
    }
    // Pass through common non-plain objects that shouldn't be recursed into.
    // scrubDeep only aims to redact keys from plain objects and arrays.
    if (value instanceof Date || value instanceof Map || value instanceof Set) {
        return value;
    }
    // If it's a non-plain object (has a custom constructor other than Object),
    // pass it through untouched to avoid accidentally breaking class instances.
    // Objects with no prototype (constructor is undefined) are treated as plain.
    const ctor = value.constructor;
    if (ctor && ctor !== Object && !Array.isArray(value)) {
        return value;
    }
    if (Array.isArray(value)) {
        return scrubArray(value, depth, actualState);
    }
    return scrubObject(value, depth, actualState);
}
function scrubArray(value, depth, state) {
    const scrubbedArray = [];
    for (const item of value){
        if (state.nodes >= MAX_NODES) {
            scrubbedArray.push("[node-limited]");
            break;
        }
        scrubbedArray.push(scrubDeep(item, depth + 1, state));
    }
    return scrubbedArray;
}
function scrubObject(value, depth, state) {
    const scrubbed = {};
    for (const [key, nested] of Object.entries(value)){
        if (state.nodes >= MAX_NODES) {
            scrubbed["[truncated]"] = "[node-limited]";
            break;
        }
        if (isDenylistedKey(key)) {
            continue;
        }
        scrubbed[key] = scrubDeep(nested, depth + 1, state);
    }
    return scrubbed;
}
}),
"[project]/src/context/shared/observability/infrastructure/scrubSentryEvent.ts [instrumentation-edge] (ecmascript)", ((__turbopack_context__) => {
"use strict";

__turbopack_context__.s([
    "scrubSentryEvent",
    ()=>scrubSentryEvent,
    "scrubSentrySpan",
    ()=>scrubSentrySpan
]);
var __TURBOPACK__imported__module__$5b$project$5d2f$src$2f$context$2f$shared$2f$observability$2f$domain$2f$redaction$2e$ts__$5b$instrumentation$2d$edge$5d$__$28$ecmascript$29$__ = __turbopack_context__.i("[project]/src/context/shared/observability/domain/redaction.ts [instrumentation-edge] (ecmascript)");
;
function scrubSentryEvent(event) {
    if (event.extra) {
        event.extra = scrubStructured(event.extra);
    }
    if (event.contexts) {
        event.contexts = scrubStructured(event.contexts);
    }
    if (event.user) {
        event.user = scrubStructured(event.user);
    }
    if (event.breadcrumbs) {
        event.breadcrumbs = scrubStructured(event.breadcrumbs);
    }
    if (event.spans) {
        event.spans = scrubStructured(event.spans);
    }
    if (event.tags) {
        event.tags = scrubStructured(event.tags);
    }
    if (event.request) {
        scrubRequest(event.request);
    }
    return event;
}
function scrubSentrySpan(span) {
    try {
        span.attributes = scrubStructured(span.attributes);
        span.name = scrubSpanName(span.name);
        if (span.links) {
            span.links = scrubStructured(span.links);
        }
        return span;
    } catch  {
        // The SDK wraps this hook and, when it throws, sends the span it was handed — unscrubbed. A
        // failure here must therefore lose the span's data rather than let it through.
        return {
            ...span,
            name: __TURBOPACK__imported__module__$5b$project$5d2f$src$2f$context$2f$shared$2f$observability$2f$domain$2f$redaction$2e$ts__$5b$instrumentation$2d$edge$5d$__$28$ecmascript$29$__["REDACTION_SENTINEL"],
            attributes: {},
            links: undefined
        };
    }
}
/**
 * A request span is named `<METHOD> <target>` (`GET /api/v1/audit?actorId=…`), so the URL rule,
 * which recognises a value by how it STARTS, would never reach the target behind the method.
 * The first word is set aside and the remainder judged on its own; a name of any other shape is
 * judged whole.
 */ function scrubSpanName(name) {
    const wordEnd = name.search(/\s/);
    if (wordEnd <= 0) {
        return scrubUrlLikeValue(name);
    }
    const target = name.slice(wordEnd).trimStart();
    const method = name.slice(0, name.length - target.length);
    const scrubbed = scrubUrlLikeValue(target);
    return scrubbed === target ? scrubUrlLikeValue(name) : `${method}${scrubbed}`;
}
/**
 * The denylist pass, then the URL pass over what survived.
 *
 * Applied to EVERY structured surface rather than to the ones known to carry URLs. Naming the
 * surfaces was the defect: the URL pass was pointed at `breadcrumbs` alone, and span data —
 * present on a sampled fraction of every traced fetch — carried `url`, `http.url`, `url.full` and
 * `http.query` straight through, the whole request URL three times over. The vocabulary was
 * already right; it was simply never asked about that surface.
 *
 * Order matters: a key the denylist strips has no URL left to scrub, and the reverse order would
 * scrub a value that was about to be dropped.
 */ function scrubStructured(value) {
    return scrubUrlLikeValues((0, __TURBOPACK__imported__module__$5b$project$5d2f$src$2f$context$2f$shared$2f$observability$2f$domain$2f$redaction$2e$ts__$5b$instrumentation$2d$edge$5d$__$28$ecmascript$29$__["scrubDeep"])(value), 0);
}
/**
 * How deep the URL pass walks. Mirrors {@link scrubDeep}'s own bound, which runs first and
 * replaces anything past it with a marker string — so a deeper limit here could not reach
 * further even in principle.
 */ const MAX_URL_PASS_DEPTH = 8;
/**
 * A value the SDK wrote as a URL, or as the query of one. Matched by SHAPE rather than by the key
 * it sits under, because a key list is exactly what failed for this class twice — in the access
 * log (#389/#803) and here. The SDK puts the URL under `data.url` for a fetch breadcrumb,
 * `data.from`/`data.to` for a history entry, and `url` / `http.url` / `url.full` / `http.query`
 * for a fetch span; a hand-authored crumb names it whatever it likes, and the rule must not depend
 * on having guessed any of those.
 *
 * `http.query` is the reason the second arm exists: it is a bare `?a=b`, which is neither
 * absolute nor root-relative and would sail past a rule that only knows what a whole URL looks like.
 */ function scrubUrlLikeValue(value) {
    if (value.startsWith("?")) {
        return `?${scrubQueryString(value.slice(1))}`;
    }
    return /^(?:https?:\/\/|\/)/i.test(value) && value.includes("?") ? scrubUrl(value) : value;
}
/** Rewrites every URL-shaped string in a structure, to {@link MAX_URL_PASS_DEPTH}. */ function scrubUrlLikeValues(value, depth) {
    if (typeof value === "string") {
        return scrubUrlLikeValue(value);
    }
    if (depth >= MAX_URL_PASS_DEPTH || value === null || typeof value !== "object") {
        return value;
    }
    if (Array.isArray(value)) {
        return value.map((item)=>scrubUrlLikeValues(item, depth + 1));
    }
    // Same reading as scrubDeep: a non-plain object (Date, Map, a class instance) is passed through
    // rather than rebuilt, so nothing here can break an instance the SDK attached.
    const ctor = value.constructor;
    if (ctor && ctor !== Object) {
        return value;
    }
    const record = value;
    const uploadRoute = namesUploadRoute(record);
    const scrubbed = {};
    for (const [key, nested] of Object.entries(record)){
        scrubbed[key] = typeof nested === "string" && QUERY_KEY.test(key) ? scrubBareQuery(nested, uploadRoute) : scrubUrlLikeValues(nested, depth + 1);
    }
    return scrubbed;
}
/** Where a span or a breadcrumb names its request, under the spellings the SDK versions have used. */ const URL_KEYS = [
    "url",
    "http.url",
    "url.full",
    "url.path",
    "http.target"
];
/**
 * Whether a structure names the upload route under any of {@link URL_KEYS}: its detached query keys — which
 * carry no path of their own — are then withheld whole, as the route's URL is.
 */ function namesUploadRoute(record) {
    return URL_KEYS.some((key)=>{
        const candidate = record[key];
        return typeof candidate === "string" && (0, __TURBOPACK__imported__module__$5b$project$5d2f$src$2f$context$2f$shared$2f$observability$2f$domain$2f$redaction$2e$ts__$5b$instrumentation$2d$edge$5d$__$28$ecmascript$29$__["withholdsWholeQuery"])(pathOf(candidate));
    });
}
/** A URL or path with its query and fragment cut off. */ function pathOf(url) {
    const cut = url.search(/[?#]/);
    return cut === -1 ? url : url.slice(0, cut);
}
/**
 * A key naming a query string: the SDK's `url.query`, the older `http.query`, a `query_string`.
 * The one place this pass reads a key rather than a shape, and necessarily so: the SDK writes
 * `url.query` with its `?` removed, and a bare `actorId=…&x=1` looks like no URL at all — measured,
 * the shape rule passed it through on every traced fetch and every outgoing-request breadcrumb.
 */ const QUERY_KEY = /(?:^|[._])query(?:_string)?$/i;
/**
 * A query string with or without its leading `?`, scrubbed param by param — or withheld whole when the
 * structure it sits in names the upload route.
 */ function scrubBareQuery(value, uploadRoute) {
    if (uploadRoute && value !== "" && value !== "?") {
        return value.startsWith("?") ? `?${__TURBOPACK__imported__module__$5b$project$5d2f$src$2f$context$2f$shared$2f$observability$2f$domain$2f$redaction$2e$ts__$5b$instrumentation$2d$edge$5d$__$28$ecmascript$29$__["REDACTION_SENTINEL"]}` : __TURBOPACK__imported__module__$5b$project$5d2f$src$2f$context$2f$shared$2f$observability$2f$domain$2f$redaction$2e$ts__$5b$instrumentation$2d$edge$5d$__$28$ecmascript$29$__["REDACTION_SENTINEL"];
    }
    return value.startsWith("?") ? scrubUrlLikeValue(value) : scrubQueryString(value);
}
/**
 * Scrubs the caller-controlled `request` sub-objects in place: the structured
 * `data` / `headers` / `cookies` via both the denylist and the URL-shape pass
 * (a captured body/header/cookie is exactly as caller-controlled as `extra` or
 * `contexts`, so a URL-shaped value hides here the same way), and the raw
 * `query_string` + `url` query (strings that bypass key-based filtering, so they
 * are parsed param-by-param).
 */ function scrubRequest(request) {
    const { data, headers, cookies, query_string: qs, url } = request;
    if (data) {
        if (typeof data === "object") {
            request.data = scrubStructured(data);
        } else if (typeof data === "string" && data.startsWith("{")) {
            request.data = tryScrubJson(data);
        }
    }
    if (headers) {
        request.headers = redactRefererIn(scrubStructured(headers));
    }
    if (cookies) {
        request.cookies = scrubStructured(cookies);
    }
    if (typeof qs === "string" && qs !== "") {
        request.query_string = typeof url === "string" && (0, __TURBOPACK__imported__module__$5b$project$5d2f$src$2f$context$2f$shared$2f$observability$2f$domain$2f$redaction$2e$ts__$5b$instrumentation$2d$edge$5d$__$28$ecmascript$29$__["withholdsWholeQuery"])(pathOf(url)) ? __TURBOPACK__imported__module__$5b$project$5d2f$src$2f$context$2f$shared$2f$observability$2f$domain$2f$redaction$2e$ts__$5b$instrumentation$2d$edge$5d$__$28$ecmascript$29$__["REDACTION_SENTINEL"] : scrubQueryString(qs);
    }
    if (typeof url === "string") {
        request.url = scrubUrl(url);
    }
}
/**
 * `Referer` is the one header whose value IS a URI, so the key-based scrub above cannot help it. Left alone
 * it carries the referring document's whole URL — for anything fired from the audit screen, the person ids
 * that screen holds — into a third-party sink with retention of its own.
 */ function redactRefererIn(headers) {
    const redacted = {};
    for (const [name, value] of Object.entries(headers)){
        const isReferer = name.toLowerCase() === "referer";
        redacted[name] = isReferer && typeof value === "string" ? scrubUrl(value) : value;
    }
    return redacted;
}
/** Attempt to scrub stringified JSON bodies which would otherwise bypass redaction. */ function tryScrubJson(data) {
    try {
        const parsed = JSON.parse(data);
        return JSON.stringify(scrubStructured(parsed));
    } catch  {
        // Fall back to original if not valid JSON; we do not log here to avoid
        // noise on every non-JSON POST body (e.g. form-data).
        return data;
    }
}
/**
 * Cleans a raw `a=b&c=d` query string. Both families of sensitive value — the denylisted secrets and the
 * identity axes — keep their key and lose their value to the sentinel, which is the rule for a URI and
 * not the strip semantics the recursive filter applies to structured keys: a URL's diagnostic worth is
 * its shape, and a reader has to be able to tell a request that carried a token from one that did not.
 * The API writes the same token over the same axes in the access log and in the per-error log line, so
 * an event lines up with them.
 *
 * Sentry is a third-party sink with retention of its own that no erasure path reaches, so a person id
 * that arrives here outlives the erasure the application confirmed to the subject.
 */ function scrubQueryString(queryString) {
    const outcome = {
        redacted: false
    };
    const scrubbed = scrubPairs(queryString, 0, outcome);
    // Only a query that WAS carrying something sensitive is rewritten. `URLSearchParams` normalises
    // whatever it round-trips — `%20` becomes `+`, a trailing `?` is dropped, and a value with no
    // `=` gains one — so rewriting unconditionally corrupted strings that merely LOOK like a URL:
    // measured, `/help? what now` came back `/help?+what+now=`, a sentence turned into a fabricated
    // parameter. It also flattened the encoding depth an operator reads the request by, which is the
    // very reason `scrubNestedUri` one level down already applies this same rule.
    return outcome.redacted ? scrubbed : queryString;
}
/**
 * How far a URI carried inside a value is followed. Mirrors the API's
 * `RequestUriRedaction::MAX_NESTED_URI_DEPTH`: one level reaches `?next=<the whole audit URL>`, and the
 * second reaches the same URL wrapped once more — the shape a client produces when an expired session
 * bounces through the login redirect twice. Stopping a level short of the API is not a smaller guarantee,
 * it is the same identifier kept out of one sink and let into the other.
 */ const MAX_NESTED_URI_DEPTH = 2;
/**
 * Every rule above matches a parameter NAME, and that misses a whole class: when a session expires the
 * client navigates to `/login?next=<the entire audit URL>`, so the ids that screen holds arrive under a
 * name no denylist will ever contain. A value that is itself a URI is therefore followed and scrubbed by
 * the same vocabulary, to the bound above.
 */ function scrubNestedUri(value, depth, outcome) {
    const decoded = (0, __TURBOPACK__imported__module__$5b$project$5d2f$src$2f$context$2f$shared$2f$observability$2f$domain$2f$redaction$2e$ts__$5b$instrumentation$2d$edge$5d$__$28$ecmascript$29$__["decodeUntilQuerySurfaces"])(value);
    const queryStart = decoded.indexOf("?");
    if (queryStart === -1) {
        return value;
    }
    const nested = {
        redacted: false
    };
    const scrubbed = `${decoded.slice(0, queryStart + 1)}${scrubPairs(decoded.slice(queryStart + 1), depth, nested)}`;
    // Only a value that WAS carrying an identifier is rewritten. Returning the caller's bytes otherwise keeps
    // the encoding depth an operator reads the request by, which decoding here would otherwise flatten.
    if (!nested.redacted) {
        return value;
    }
    outcome.redacted = true;
    return scrubbed;
}
function scrubPairs(query, depth, outcome) {
    const params = new URLSearchParams(query);
    const scrubbed = new URLSearchParams();
    for (const [key, value] of params){
        if ((0, __TURBOPACK__imported__module__$5b$project$5d2f$src$2f$context$2f$shared$2f$observability$2f$domain$2f$redaction$2e$ts__$5b$instrumentation$2d$edge$5d$__$28$ecmascript$29$__["isDenylistedKey"])(key) || (0, __TURBOPACK__imported__module__$5b$project$5d2f$src$2f$context$2f$shared$2f$observability$2f$domain$2f$redaction$2e$ts__$5b$instrumentation$2d$edge$5d$__$28$ecmascript$29$__["isIdentityAxisKey"])(key)) {
            scrubbed.append(key, __TURBOPACK__imported__module__$5b$project$5d2f$src$2f$context$2f$shared$2f$observability$2f$domain$2f$redaction$2e$ts__$5b$instrumentation$2d$edge$5d$__$28$ecmascript$29$__["REDACTION_SENTINEL"]);
            outcome.redacted = true;
            continue;
        }
        const follows = depth < MAX_NESTED_URI_DEPTH;
        scrubbed.append(key, follows ? scrubNestedUri(value, depth + 1, outcome) : value);
    }
    return scrubbed.toString();
}
/** Strips denylisted params from a URL's query, preserving the path and hash. */ function scrubUrl(url) {
    const hashStart = url.indexOf("#");
    const pathAndQuery = hashStart === -1 ? url : url.slice(0, hashStart);
    const hash = hashStart === -1 ? "" : url.slice(hashStart);
    const queryStart = pathAndQuery.indexOf("?");
    if (queryStart === -1) {
        return pathAndQuery + hash;
    }
    const path = pathAndQuery.slice(0, queryStart);
    const query = pathAndQuery.slice(queryStart + 1);
    if ((0, __TURBOPACK__imported__module__$5b$project$5d2f$src$2f$context$2f$shared$2f$observability$2f$domain$2f$redaction$2e$ts__$5b$instrumentation$2d$edge$5d$__$28$ecmascript$29$__["withholdsWholeQuery"])(path)) {
        return `${path}?${__TURBOPACK__imported__module__$5b$project$5d2f$src$2f$context$2f$shared$2f$observability$2f$domain$2f$redaction$2e$ts__$5b$instrumentation$2d$edge$5d$__$28$ecmascript$29$__["REDACTION_SENTINEL"]}${hash}`;
    }
    const scrubbedQuery = scrubQueryString(query);
    if (scrubbedQuery === query) {
        return url;
    }
    const result = scrubbedQuery === "" ? path : `${path}?${scrubbedQuery}`;
    return result + hash;
}
}),
"[project]/src/context/shared/observability/infrastructure/sentryInitOptions.ts [instrumentation-edge] (ecmascript)", ((__turbopack_context__) => {
"use strict";

__turbopack_context__.s([
    "sentryInitOptions",
    ()=>sentryInitOptions
]);
var __TURBOPACK__imported__module__$5b$project$5d2f$src$2f$context$2f$shared$2f$environment$2f$domain$2f$AppEnv$2e$ts__$5b$instrumentation$2d$edge$5d$__$28$ecmascript$29$__ = __turbopack_context__.i("[project]/src/context/shared/environment/domain/AppEnv.ts [instrumentation-edge] (ecmascript)");
var __TURBOPACK__imported__module__$5b$project$5d2f$src$2f$context$2f$shared$2f$observability$2f$domain$2f$redaction$2e$ts__$5b$instrumentation$2d$edge$5d$__$28$ecmascript$29$__ = __turbopack_context__.i("[project]/src/context/shared/observability/domain/redaction.ts [instrumentation-edge] (ecmascript)");
var __TURBOPACK__imported__module__$5b$project$5d2f$src$2f$context$2f$shared$2f$observability$2f$infrastructure$2f$scrubSentryEvent$2e$ts__$5b$instrumentation$2d$edge$5d$__$28$ecmascript$29$__ = __turbopack_context__.i("[project]/src/context/shared/observability/infrastructure/scrubSentryEvent.ts [instrumentation-edge] (ecmascript)");
;
;
;
/** Header-name fragments that carry a client address or an authenticated user. */ const IP_AND_IDENTITY_HEADERS = [
    "forwarded",
    "-ip",
    "remote-",
    "via",
    "-user"
];
/**
 * Query-parameter names the SDK filters at the source, before any hook runs, on every surface it
 * writes a URL to. The SDK matches each entry as a case-insensitive substring of the decoded
 * name, so `[value]` covers the search grammar's `filters[N][value]` in every spelling the wire
 * uses, and the cursor keys over-match (`createdAfter`), which is the safe direction on this surface.
 * {@link scrubSentryEvent} and {@link scrubSentrySpan} still run afterwards, because a name
 * list cannot see an identifier carried inside another URL (`?next=<the audit URL>`).
 */ const SENSITIVE_QUERY_PARAMS = [
    ...IP_AND_IDENTITY_HEADERS,
    ...__TURBOPACK__imported__module__$5b$project$5d2f$src$2f$context$2f$shared$2f$observability$2f$domain$2f$redaction$2e$ts__$5b$instrumentation$2d$edge$5d$__$28$ecmascript$29$__["IDENTITY_AXES"],
    ...__TURBOPACK__imported__module__$5b$project$5d2f$src$2f$context$2f$shared$2f$observability$2f$domain$2f$redaction$2e$ts__$5b$instrumentation$2d$edge$5d$__$28$ecmascript$29$__["QUERY_KEYS"],
    ...__TURBOPACK__imported__module__$5b$project$5d2f$src$2f$context$2f$shared$2f$observability$2f$domain$2f$redaction$2e$ts__$5b$instrumentation$2d$edge$5d$__$28$ecmascript$29$__["CURSOR_KEYS"],
    "[value]"
];
/**
 * Every collection category, each set explicitly. Leaving `dataCollection` unset, or a category
 * out of it, is NOT the restrictive choice: the SDK then collects cookies, user info, every
 * request and response body, database query data, queue payloads and stack-frame variables, so
 * an absent key is a grant. The test pins the key set, so a category a later SDK adds has to be
 * decided here rather than inherited.
 */ const DATA_COLLECTION = {
    userInfo: false,
    cookies: false,
    httpHeaders: {
        request: {
            deny: IP_AND_IDENTITY_HEADERS
        },
        response: {
            deny: IP_AND_IDENTITY_HEADERS
        }
    },
    httpBodies: [],
    urlQueryParams: {
        deny: SENSITIVE_QUERY_PARAMS
    },
    graphQL: {
        document: false,
        variables: false
    },
    genAI: {
        inputs: false,
        outputs: false
    },
    databaseQueryData: false,
    queues: false,
    stackFrameVariables: false,
    frameContextLines: 5
};
/** Full tracing in dev (only the developer hits `erpify-pwa-dev`) for local verification. */ const DEV_TRACES_SAMPLE_RATE = 1;
/** Sampled tracing in staging/prod — parity with the API's prod `SENTRY_TRACES_SAMPLE_RATE`. */ const PROD_TRACES_SAMPLE_RATE = 0.2;
function sentryInitOptions() {
    // Trim so a whitespace-only value doesn't pass the gate and init the SDK with
    // an invalid DSN (and stays consistent with createTelemetry's sink gate).
    const dsn = process.env.NEXT_PUBLIC_SENTRY_DSN?.trim();
    if (!dsn) {
        return null;
    }
    const appEnv = ("TURBOPACK compile-time value", "dev");
    // The local prod rehearsal builds with APP_ENV=prod against the prod project; this override is
    // what keeps its events from reading as the real deployment's. Empty falls back to the app env.
    const environment = process.env.NEXT_PUBLIC_SENTRY_ENVIRONMENT?.trim() || appEnv;
    return {
        dsn,
        environment,
        dataCollection: DATA_COLLECTION,
        tracesSampleRate: appEnv === __TURBOPACK__imported__module__$5b$project$5d2f$src$2f$context$2f$shared$2f$environment$2f$domain$2f$AppEnv$2e$ts__$5b$instrumentation$2d$edge$5d$__$28$ecmascript$29$__["AppEnv"].DEVELOPMENT ? DEV_TRACES_SAMPLE_RATE : PROD_TRACES_SAMPLE_RATE,
        // Scrub both error events and spans (tracing is on in every env), so neither a
        // denylisted key nor a request URL can ride out on a traced payload. Spans are
        // streamed one at a time and never pass through `beforeSend`, so a traced fetch's
        // URL attributes are reachable only from `beforeSendSpan`.
        beforeSend: __TURBOPACK__imported__module__$5b$project$5d2f$src$2f$context$2f$shared$2f$observability$2f$infrastructure$2f$scrubSentryEvent$2e$ts__$5b$instrumentation$2d$edge$5d$__$28$ecmascript$29$__["scrubSentryEvent"],
        beforeSendSpan: __TURBOPACK__imported__module__$5b$project$5d2f$src$2f$context$2f$shared$2f$observability$2f$infrastructure$2f$scrubSentryEvent$2e$ts__$5b$instrumentation$2d$edge$5d$__$28$ecmascript$29$__["scrubSentrySpan"],
        // Pinned rather than defaulted: with the option absent, the node and edge SDKs read
        // `SENTRY_TRACE_LIFECYCLE` from the environment, and `static` there would make the SDK skip
        // `beforeSendSpan` — every server span would leave unscrubbed with no hook to stop it.
        traceLifecycle: "stream"
    };
}
}),
]);

//# sourceMappingURL=%5Broot-of-the-server%5D__0sa_dt54vla9j._.js.map