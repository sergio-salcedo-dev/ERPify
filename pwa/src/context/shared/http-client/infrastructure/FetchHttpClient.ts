import { inject, injectable } from "inversify";
import { isProblemDetails } from "@/context/shared/error/domain/ProblemDetails";
import { receivedIn } from "@/context/shared/error/domain/problemLanguage";
import { parseLocale } from "@/context/shared/i18n/domain/Locale";
import { HttpError } from "../domain/HttpError";
import {
  MALFORMED_RESPONSE_ENVELOPE,
  NETWORK_ERROR,
  REQUEST_TIMEOUT,
  type HttpClient,
  type RequestOptions,
  type ResponseGuard,
  type UploadProgress,
} from "../domain/HttpClient";
import type { DownloadedFile, FileDownloader } from "../domain/FileDownloader";
import { HttpStatus } from "../domain/HttpStatus";
import { documentLocale } from "@/context/shared/i18n/infrastructure/documentLocale";
import type { DebugTokenObserver } from "@/context/shared/debug-token/domain/DebugTokenObserver";
import { NoopDebugTokenObserver } from "@/context/shared/debug-token/infrastructure/NoopDebugTokenObserver";
import type { Telemetry } from "@/context/shared/observability/domain/Telemetry";
import { NoopTelemetry } from "@/context/shared/observability/infrastructure/NoopTelemetry";
import { apiScope } from "@/context/shared/observability/domain/TelemetryScope";
import { uuidV7 } from "@/context/shared/uuid/infrastructure/uuidV7";
import { Routes } from "@/context/shared/routing/domain/Routes";
import { safeInternalPath } from "@/context/shared/navigation/domain/safeInternalPath";
import {
  hardNavigate,
  type HardNavigationFailure,
} from "@/context/shared/navigation/infrastructure/hardNavigate";
import {
  credentialReplacedSince,
  credentialReplacementReloadIsOwed,
  deferCredentialReplacementReload,
  takeCredentialReplacement,
} from "@/context/shared/navigation/infrastructure/credentialReplacement";
import {
  claimDeparture,
  releaseDeparture,
  DepartureReason,
} from "@/context/shared/navigation/application/departure";
import { API_ENDPOINTS } from "./ApiEndpoints";
import {
  ACTIVE_MEMBERSHIP_CHANGED,
  askWhoIsSignedIn,
  currentSessionTag,
  rememberSessionTag,
  SESSION_TAG_HEADER,
} from "./sessionTag";

function trimBase(url: string): string {
  return url.replace(/\/$/, "");
}

// How many times this document will try the expiry bounce before it stops trying.
//
// Releasing the claim on a navigation that never committed is what keeps a later 401 from being
// swallowed for ever — but the NEXT 401 then re-claims and re-blanks the app for another commit
// budget, and `useMercureRealtime`'s reconnect re-fires `authorize()` through this client. In a
// navigable that drops navigations the app therefore cycles blank/usable indefinitely, unmounting
// the whole tree each time and taking page state and unsaved input with it.
//
// Two, because the first give-up is indistinguishable from a slow-but-real navigation — the
// commit oracle is one-sided by construction — while a second one says the document is staying.
//
// What happens at the cap is the part that took a second look. Giving up by RELEASING the claim
// was the obvious spelling and it was wrong: the curtain, and the client-side `Link` to /login it
// carries, are the user's only remaining exit in a navigable that drops document navigations, and
// releasing takes them away exactly when they are needed — the Sign out entry cannot help either,
// since it leaves through the same dropped mechanism. So the last attempt KEEPS the claim: the
// curtain stays up, its `Link` still routes client-side, and no further bounce is ever attempted,
// which is what stops the flapping without spending the affordance.
//
// Kept, not merely bounded: once this cap is reached the claim stays SESSION_EXPIRED for the
// rest of the document's life, and with it RequireAuth's own redirect effect (gated on the same
// claim) never fires again either — the curtain's `Link` is the only route out from that point
// on. Accepted, since the alternative was flapping the whole app blank/usable; a document reaching
// the cap is rare enough (two DEMONSTRABLY failed navigations in a navigable that drops them) that
// the manual link is a reasonable floor rather than a dead end.
const MAX_EXPIRY_BOUNCES = 2;

// Which reports count towards the cap. Keyed by every report there is, so a new one cannot be
// added without deciding it here. `preempted` is a bounce a later navigation took the document
// from, not one that stayed: counted, it could reach the cap on a bounce nobody saw fail and keep
// "session expired" claimed over the sign-out that took over. Its claim is still released, since
// the navigation that took over is the one that needs it.
const BOUNCE_DEMONSTRABLY_STAYED: Record<HardNavigationFailure, boolean> = {
  refused: true,
  superseded: true,
  "not-committed": true,
  preempted: false,
};

// Per document, like the claim it guards: a committed navigation discards this module with the
// rest of the document, so only a bounce that DEMONSTRABLY failed is ever counted.
let bouncesGivenUpOn = 0;

/** Test seam: a module counter outlives a test file, and a stale one silences the next test. */
export function resetExpiryBounceBudget(): void {
  bouncesGivenUpOn = 0;
}

// How long any single request is given before the client gives up on it. A default, not a
// policy: it exists because "no request hangs forever" is a transport invariant and this
// module is the only place that can hold it for every caller. Before it, the sole enforcer
// in the tree was a timer owned by a layout component, which bounded exactly one call.
const DEFAULT_TIMEOUT_MS = 30_000;

/** A response whose body has already been drained, inside the request's budget. */
interface ReadResponse {
  res: Response;
  raw: string;
}

// Endpoints whose 401/403 is a handshake outcome, not a mid-session expiry:
//  - `/me` is the cold-load probe the AuthProvider owns; a redirect here would
//    loop the unauthenticated landing (AuthProvider sets `unauthenticated` and
//    RequireAuth does the routing).
//  - `/backoffice/login` reports bad credentials on the login page itself.
//  - `/backoffice/invitations/accept`, `/backoffice/reset-password` and
//    `/backoffice/recovery/redeem` run for an as-yet-unauthenticated user; an
//    origin/CSRF rejection is a handshake failure the token-action screen owns,
//    so it must not be bounced to `/login?reason=session-expired`. Their 401 does
//    not come from the firewall — all three are PUBLIC_ACCESS — it comes from the
//    session mint when the identity was erased while the request was in flight;
//    that is why "the firewall cannot 401 these" is not a reason to drop any of
//    them from this list. A missing or malformed `X-CSRF-Token` is a 403
//    `forbidden`, which no caller here treats as an expired session.
//    The redemption is the one that would hurt most: it exists for somebody who
//    CANNOT log in, so bouncing them to the login screen with "session expired"
//    is both false and a dead end.
//  - `/sessions/revoke-current` IS the sign-out call. On an already-expired
//    session it 401s, and bouncing that would race the sign-out's own
//    navigation and strand the user on "session expired" instead of the public
//    landing they asked for.
// Every other gated 401 means "was authenticated, now isn't".
//
// This list exempts the sign-out CALL and nothing else in flight beside it. What covers the rest —
// a dashboard poll, a Mercure authorize, a list refetch, any of which can 401 in the same window —
// is the departure claim below, which the sign-out takes before it revokes.
function isAuthHandshakeEndpoint(input: string): boolean {
  const path = input.split("?")[0];
  return (
    path.endsWith(API_ENDPOINTS.IDENTITY.ME) ||
    path.endsWith(API_ENDPOINTS.BACKOFFICE.LOGIN) ||
    path.endsWith(API_ENDPOINTS.BACKOFFICE.INVITATIONS.ACCEPT) ||
    path.endsWith(API_ENDPOINTS.BACKOFFICE.RESET_PASSWORD) ||
    path.endsWith(API_ENDPOINTS.BACKOFFICE.RECOVERY_REDEEM) ||
    path.endsWith(API_ENDPOINTS.IDENTITY.SESSIONS_REVOKE_CURRENT)
  );
}

// The page of somebody who is not signed in yet, or is about to be as somebody else. It holds what they typed, or the
// token of a link that is in no other place, and nothing of the session the browser may hold: no answer about that
// session is a reason to take it away.
const CREDENTIAL_PAGES: ReadonlySet<string> = new Set([
  Routes.LOGIN,
  Routes.FORGOT_PASSWORD,
  Routes.RESET_PASSWORD,
  Routes.ACCEPT_INVITATION,
  Routes.RECOVERY,
]);

function isOnACredentialPage(): boolean {
  return CREDENTIAL_PAGES.has(globalThis.location.pathname);
}

function reloadUnderTheNewCookie(): void {
  if (!claimDeparture(DepartureReason.CREDENTIAL_REPLACED)) return;
  const here = `${globalThis.location.pathname}${globalThis.location.search}`;
  hardNavigate(safeInternalPath(here, Routes.BACKOFFICE), releaseDeparture);
}

// Browser-only: bounce an expired session to /login once, preserving the blocked
// target in `?next=` (open-redirect-guarded) and flagging the reason. No-op during
// SSR (no document/location) and for the auth-handshake endpoints above.
function redirectToLoginOnSessionExpiry(input: string): void {
  if (typeof window === "undefined") return;
  if (isAuthHandshakeEndpoint(input)) return;
  // Already on /login: the bounce would replace the document with itself, and the claim is
  // module state that a fresh document resets — so a 401 raised from this screen could
  // reload it for as long as the call keeps failing.
  if (globalThis.location.pathname === Routes.LOGIN) return;
  if (isOnACredentialPage()) {
    askWhoIsSignedIn();
    return;
  }
  if (bouncesGivenUpOn >= MAX_EXPIRY_BOUNCES) return;
  // A 401 right after this browser replaced its own credential is the old cookie meeting the new
  // session, not an expiry: reload under the new cookie instead of sending the user to a login screen
  // that tells them the change they just made threw them out. Taken at most once per replacement, so a
  // document that keeps getting 401 falls through to the bounce below instead of reloading for ever.
  if (takeCredentialReplacement()) {
    // A surface showing a once-only credential holds the reload until it is acknowledged.
    if (deferCredentialReplacementReload(reloadUnderTheNewCookie)) return;
    reloadUnderTheNewCookie();
    return;
  }
  // A surface is still holding the reload an earlier 401 of this replacement asked for, and the
  // replacement is recent enough for this 401 to be the same stale cookie. Bouncing it would put a
  // login screen saying the session expired over the content the hold protects.
  if (credentialReplacementReloadIsOwed()) return;
  // What a surface shows once is lost with the document here too, so the bounce waits for it to be acknowledged. Whoever
  // was left without access by the very change that issued it has no other session to load. A change of session still on
  // its way holds it too, and then its outcome says what this 401 was.
  const answeredAt = Date.now();
  const onceReleased = (): void => {
    if (credentialReplacedSince(answeredAt)) reloadUnderTheNewCookie();
    else redirectToLoginOnSessionExpiry(input);
  };
  if (deferCredentialReplacementReload(onceReleased)) return;
  // Losing the claim is not a failure to report. Either a sign-out is already leaving — and it is
  // going somewhere better than "session expired" — or another 401 in this same burst already
  // started the bounce. Both are the single flight working.
  if (!claimDeparture(DepartureReason.SESSION_EXPIRED)) return;
  const current = `${globalThis.location.pathname}${globalThis.location.search}`;
  const next = encodeURIComponent(safeInternalPath(current, Routes.BACKOFFICE));
  // A router is unreachable from here: this is a module-level function inside an
  // infrastructure adapter, so there is no render phase for redirect() and no React
  // context for useRouter(). A full-document navigation is also what this path wants —
  // the session is gone, so discarding every piece of in-memory client state is the
  // point, not a side effect. replace() rather than assign() so the dead, now
  // unauthenticated page does not sit in history one Back press away.
  //
  // Releasing the claim on failure covers BOTH ways the document can stay: a refusal, which
  // raises, and an ignored navigation, which does not. The second is the one that used to
  // wedge this adapter — every later 401 in the document swallowed, no bounce and no signal.
  //
  // Except on the last attempt, where the claim is deliberately kept — see MAX_EXPIRY_BOUNCES.
  hardNavigate(`${Routes.LOGIN}?next=${next}&reason=session-expired`, (failure) => {
    if (BOUNCE_DEMONSTRABLY_STAYED[failure]) bouncesGivenUpOn += 1;
    if (bouncesGivenUpOn >= MAX_EXPIRY_BOUNCES) return;
    releaseDeparture();
  });
}

// The server refused this page because the browser's session is not the one it was drawn for any more. Whatever the
// page shows, and holds unsaved, belongs to the session left behind, so the document is loaded again. The new one
// starts with no tag and learns the current one, so it cannot be refused for the same reason and reload for ever.
//
// It keeps the path and drops the query, because a cursor or a filter there may carry an id of the organization left.
// A surface showing a once-only credential holds it, as it holds the reload of a replaced credential. A page for whoever
// has no session yet shows nothing of the one left behind, so it stays and asks who is signed in now.
function reloadForTheCurrentSession(): void {
  if (globalThis.window === undefined) return;
  if (isOnACredentialPage()) {
    askWhoIsSignedIn();
    return;
  }
  const reload = (): void => {
    if (!claimDeparture(DepartureReason.SESSION_MOVED)) return;
    hardNavigate(
      safeInternalPath(globalThis.location.pathname, Routes.BACKOFFICE),
      releaseDeparture,
    );
  };
  if (deferCredentialReplacementReload(reload)) return;
  reload();
}

function isRefusedAsStale(res: Response, raw: string): boolean {
  if (res.status !== HttpStatus.CONFLICT) return false;
  try {
    const problem: unknown = JSON.parse(raw);
    return isProblemDetails(problem) && problem.type === ACTIVE_MEMBERSHIP_CHANGED;
  } catch {
    return false;
  }
}

function browserApiBase(): string {
  const v = process.env.NEXT_PUBLIC_API_BASE_URL?.trim();
  // why: same-origin by default. A hardcoded https://localhost broke any
  // deployment on a non-default port (e.g. worktree stacks on :8443) because
  // the CSP connect-src only allows 'self' — the cross-origin fetch was
  // blocked and banks/health never loaded. A relative base ("") is correct by
  // construction same-origin (FrankenPHP serves /api on the same origin), and
  // mirrors what BrowserMercureSubscriber / frankenphp-hot-reload already do.
  // NEXT_PUBLIC_API_BASE_URL remains the explicit cross-origin override (the
  // CSP already emits that origin in connect-src when the var is set).
  return trimBase(v || "");
}

function serverApiBase(): string {
  const internal = process.env.SYMFONY_INTERNAL_URL?.trim();
  if (internal) {
    return trimBase(internal);
  }
  const browser = browserApiBase();
  if (browser) {
    return browser;
  }
  // The server path cannot issue a relative request — there is no document
  // origin during SSR / route handlers. Rather than silently targeting
  // https://localhost:443 (which a worktree/staging stack never serves), fail
  // fast and name the two env vars an operator can set. This throws only on an
  // actual server-side fetch with both unset — never at module-init — so the
  // singleton constructed by the DI container still boots.
  throw new Error(
    "Cannot resolve a server-side API base URL: set SYMFONY_INTERNAL_URL " +
      "(internal SSR target, e.g. http://php:80) or NEXT_PUBLIC_API_BASE_URL " +
      "(public override). Neither is set.",
  );
}

// Statuses a `Response` must be built without a body for; the constructor throws otherwise.
const NULL_BODY_STATUSES: ReadonlySet<number> = new Set([101, 103, 204, 205, 304]);

function headersOf(xhr: XMLHttpRequest): Headers {
  const headers = new Headers();
  for (const line of xhr.getAllResponseHeaders().split(/\r?\n/)) {
    const colon = line.indexOf(":");
    if (colon <= 0) continue;
    headers.append(line.slice(0, colon).trim(), line.slice(colon + 1).trim());
  }
  return headers;
}

// `fetch` cannot report how much of a request body has been sent, so a caller asking for upload
// progress is served by an XMLHttpRequest instead — and only the WIRE changes: it answers a
// `Response` like `fetch` does and rejects the same way (`TypeError` on a transport failure, an
// abort through the same signal), so the budget, the expiry bounce, the debug token and the
// Problem Details parsing in `request()` run unchanged and a caller sees the very same `HttpError`
// on either path. Credentials match too: `withCredentials` stays false, which sends the session
// cookie same-origin and nowhere else — `fetch`'s default `credentials: "same-origin"`.
function sendWithProgress(
  input: string,
  init: RequestInit,
  body: Blob,
  signal: AbortSignal,
  onUploadProgress: (progress: UploadProgress) => void,
  onUploadSent?: () => void,
): Promise<Response> {
  return new Promise((resolve, reject) => {
    const abortError = (): DOMException =>
      new DOMException("The request was aborted.", "AbortError");
    if (signal.aborted) {
      reject(abortError());
      return;
    }
    const xhr = new XMLHttpRequest();
    xhr.open(init.method ?? "GET", input);
    xhr.responseType = "text";
    new Headers(init.headers).forEach((value, name) => xhr.setRequestHeader(name, value));
    xhr.upload.onprogress = (event) => {
      onUploadProgress({
        loaded: event.loaded,
        total: event.lengthComputable ? event.total : body.size,
      });
    };
    xhr.upload.onload = () => onUploadSent?.();
    // Detached once the request settles: the signal belongs to the caller's budget and outlives this
    // request, so a listener left on it would keep the XHR reachable and abort a finished request.
    const onAbortSignal = (): void => xhr.abort();
    const settle = (): void => signal.removeEventListener("abort", onAbortSignal);
    xhr.onload = () => {
      settle();
      try {
        resolve(
          new Response(NULL_BODY_STATUSES.has(xhr.status) ? null : xhr.responseText, {
            status: xhr.status,
            headers: headersOf(xhr),
          }),
        );
      } catch {
        reject(new TypeError("The response could not be read."));
      }
    };
    xhr.onerror = () => {
      settle();
      reject(new TypeError("Network request failed"));
    };
    xhr.onabort = () => {
      settle();
      reject(abortError());
    };
    signal.addEventListener("abort", onAbortSignal, { once: true });
    xhr.send(body);
  });
}

function send(
  input: string,
  init: RequestInit,
  signal: AbortSignal,
  onUploadProgress?: (progress: UploadProgress) => void,
  onUploadSent?: () => void,
): Promise<Response> {
  if (
    onUploadProgress !== undefined &&
    init.body instanceof Blob &&
    typeof XMLHttpRequest !== "undefined"
  ) {
    return sendWithProgress(input, init, init.body, signal, onUploadProgress, onUploadSent);
  }
  return fetch(input, { ...init, signal });
}

@injectable()
export class FetchHttpClient implements HttpClient, FileDownloader {
  // Optional + defaulted so the ~20 direct `new FetchHttpClient()` call sites in
  // the unit suite keep working; the container always binds a real observer, so
  // production/dev resolution never hits the default.
  constructor(
    @inject("DebugTokenObserver")
    private readonly debugTokens: DebugTokenObserver = new NoopDebugTokenObserver(),
    @inject("Telemetry")
    private readonly telemetry: Telemetry = new NoopTelemetry(),
  ) {}

  // Single fetch chokepoint: every request reads the Symfony profiler token off
  // the response (success and error paths share this) and publishes it for the
  // dev-only toolbar. No-op in prod (header absent + inert observer). It is also
  // where a request is bounded, and where a session-expiry 401 bounces the browser to
  // /login exactly once.
  //
  // The BODY is read here, inside the budget, and handed back with the response — not
  // left for the callers to read afterwards. `fetch()` resolves on response HEADERS, so
  // clearing the timer at that point armed the abort for the handshake and nothing else:
  // a response whose headers land and whose body never completes (a chunked reply held
  // open by a proxy, a half-closed connection) left the promise pending for ever, with
  // the controller already unreferenced. That is the whole invariant this module claims,
  // failing in the one direction nobody would look.
  //
  // And it is where the answer's language is asked for: the page's, over the browser's own header,
  // so a problem the API words comes back in the language of the screen that shows it. No caller
  // names it. Outside a document nothing is sent, and the API answers in English.
  private async request(
    input: string,
    init: RequestInit,
    options?: RequestOptions,
    readBody: (res: Response) => Promise<string> = (res) => res.text(),
  ): Promise<ReadResponse> {
    const locale = documentLocale();
    const headers = new Headers(init.headers);
    if (locale !== null) headers.set("Accept-Language", locale);
    const tag = currentSessionTag();
    if (tag !== null) headers.set(SESSION_TAG_HEADER, tag);
    const timeoutMs = options?.timeoutMs ?? DEFAULT_TIMEOUT_MS;
    // An AbortController rather than `AbortSignal.timeout()`: the abort has to be
    // distinguishable from an offline/DNS failure once fetch rejects, and reading the
    // controller's own signal is what tells the two apart without matching on an error name.
    const controller = new AbortController();
    const timer = setTimeout(() => controller.abort(), timeoutMs);
    const signal = options?.signal
      ? AbortSignal.any([controller.signal, options.signal])
      : controller.signal;
    // Hoisted so the catch block below can tell a body-read abort that already saw a 401
    // apart from one that never observed any status at all.
    let res: Response | undefined;
    try {
      res = await send(
        input,
        { ...init, headers },
        signal,
        options?.onUploadProgress,
        options?.onUploadSent,
      );
      rememberSessionTag(res.headers.get(SESSION_TAG_HEADER));
      const token = res.headers.get("X-Debug-Token");
      if (token) {
        this.debugTokens.publish({ token, profilerUrl: res.headers.get("X-Debug-Token-Link") });
      }
      if (res.status === HttpStatus.UNAUTHORIZED) {
        // The 401 still travels back to its caller and still throws: the HTTP contract is
        // unchanged, so no caller has to learn a second failure shape. What stops the error UI
        // painting during the unload window is <SessionExpiryCurtain>, which reads the claim this
        // call publishes — with two stated exceptions, because the curtain reads the REASON and
        // not merely that a departure is in flight. During a SIGN-OUT it stays down on purpose
        // (blanking the app would destroy the status region that announces the leaving state), so
        // a 401 from a request still in flight does paint its caller's error for that window; and
        // past the bounce cap nothing new is ever claimed, so the curtain up at that moment is the
        // terminal one.
        redirectToLoginOnSessionExpiry(input);
      }
      // Aborting mid-stream rejects this too, which is the point: it is inside the try, so
      // a stalled body surfaces as the adapter's own timeout rather than escaping as a raw
      // DOMException from a caller reading the body later.
      const raw = await readBody(res);
      if (isRefusedAsStale(res, raw)) reloadForTheCurrentSession();
      return { res, raw };
    } catch (cause) {
      if (options?.signal?.aborted) throw cause;
      if (controller.signal.aborted) {
        // The status line already landed and it was a 401. Reporting this as a timeout would
        // be the wrong shape regardless of whether this call site bounces the browser
        // (`redirectToLoginOnSessionExpiry` is a deliberate no-op for the auth-handshake
        // endpoints above, `revoke-current` included) — an empty body still resolves to the
        // same 401 through the ordinary !res.ok path below, matching what the status line
        // already said.
        if (res?.status === HttpStatus.UNAUTHORIZED) {
          return { res, raw: "" };
        }
        this.telemetry.error("The API did not answer within the request budget", {
          scope: apiScope("transport"),
          cause,
        });
        throw this.timeoutError(timeoutMs);
      }
      this.telemetry.error("Transport failure reaching the API", {
        scope: apiScope("transport"),
        cause,
      });
      throw this.transportError();
    } finally {
      clearTimeout(timer);
    }
  }

  async get<T>(url: string, validate?: ResponseGuard<T>, options?: RequestOptions): Promise<T> {
    const { res, raw } = await this.request(
      this.resolveUrl(url),
      {
        headers: { ...options?.headers, Accept: "application/json" },
        cache: "no-store",
      },
      options,
    );

    if (!res.ok) {
      throw this.toHttpError(res, raw);
    }

    return this.parseBody<T>(res, raw, url, validate);
  }

  async post<TBody, T>(
    url: string,
    body: TBody,
    validate?: ResponseGuard<T>,
    options?: RequestOptions,
  ): Promise<T> {
    return this.sendWithBody<TBody, T>("POST", url, body, validate, options);
  }

  async put<TBody, T>(
    url: string,
    body: TBody,
    validate?: ResponseGuard<T>,
    options?: RequestOptions,
  ): Promise<T> {
    return this.sendWithBody<TBody, T>("PUT", url, body, validate, options);
  }

  async patch<TBody, T>(
    url: string,
    body: TBody,
    validate?: ResponseGuard<T>,
    options?: RequestOptions,
  ): Promise<T> {
    return this.sendWithBody<TBody, T>("PATCH", url, body, validate, options);
  }

  async putRaw<T>(
    url: string,
    body: Blob,
    validate?: ResponseGuard<T>,
    options?: RequestOptions,
  ): Promise<T> {
    const { res, raw } = await this.request(
      this.resolveUrl(url),
      {
        method: "PUT",
        // No Content-Type: fetch takes it from `body.type` and sets Content-Length from the
        // blob. A caller header still goes first, and Accept is the only one this client owns.
        headers: { ...options?.headers, Accept: "application/json" },
        cache: "no-store",
        body,
      },
      options,
    );

    if (!res.ok) {
      throw this.toHttpError(res, raw);
    }

    return this.parseBody<T>(res, raw, url, validate);
  }

  async delete(url: string, options?: RequestOptions): Promise<void> {
    const { res, raw } = await this.request(
      this.resolveUrl(url),
      {
        method: "DELETE",
        headers: { ...options?.headers, Accept: "application/json" },
        cache: "no-store",
      },
      options,
    );

    if (!res.ok) {
      throw this.toHttpError(res, raw);
    }
  }

  async download(url: string, options?: RequestOptions): Promise<DownloadedFile> {
    // Read inside the request's budget like any other body, so a transfer that stalls is given up on.
    const received: { content?: Blob } = {};
    const { res, raw } = await this.request(
      this.resolveUrl(url),
      { headers: { ...options?.headers }, cache: "no-store" },
      options,
      async (answer) => {
        if (!answer.ok) return answer.text();
        received.content = await answer.blob();
        return "";
      },
    );

    if (!res.ok) {
      throw this.toHttpError(res, raw);
    }

    const { content } = received;
    if (content === undefined || String(content.size) !== res.headers.get("Content-Length")) {
      throw this.malformedEnvelope(res, `Incomplete file received from ${url.split("?")[0]}`);
    }

    return { content, contentDisposition: res.headers.get("Content-Disposition") };
  }

  private async sendWithBody<TBody, T>(
    method: "POST" | "PUT" | "PATCH",
    url: string,
    body: TBody,
    validate?: ResponseGuard<T>,
    options?: RequestOptions,
  ): Promise<T> {
    const { res, raw } = await this.request(
      this.resolveUrl(url),
      {
        method,
        headers: {
          // Caller headers first: the body is always JSON.stringify'd, so Accept and Content-Type
          // describe what this client actually sends and a caller must not be able to contradict
          // them — a "text/plain" override would ship a JSON body the API then refuses as 415.
          ...options?.headers,
          Accept: "application/json",
          "Content-Type": "application/json",
        },
        cache: "no-store",
        body: JSON.stringify(body),
        ...(options?.keepalive === true ? { keepalive: true } : {}),
      },
      options,
    );

    if (!res.ok) {
      throw this.toHttpError(res, raw);
    }

    return this.parseBody<T>(res, raw, url, validate);
  }

  // why: a 2xx whose body drifted from the expected envelope must surface as a
  // typed boundary error here, not as a TypeError deep inside a mapper (e.g. a
  // stale browser bundle fetching a newer, reshaped API response).
  private parseBody<T>(res: Response, raw: string, url: string, validate?: ResponseGuard<T>): T {
    if (!validate) {
      // why: a guard-less caller (e.g. get<void>) tolerates an empty body on ANY 2xx, not only a
      // 204 — an endpoint answering 200 with no payload must not surface as a malformed envelope.
      // Only a non-empty body that fails to parse does.
      if (raw.trim() === "") {
        return undefined as T;
      }

      try {
        return JSON.parse(raw) as T;
      } catch {
        // why: a guard-less caller still relies on this boundary's typed-error
        // contract — an unparseable 2xx body must not leak a raw SyntaxError.
        throw this.malformedEnvelope(res, `Unparseable JSON response body for ${url}`);
      }
    }

    let parsed: unknown;
    try {
      parsed = JSON.parse(raw);
    } catch {
      // why: an unparseable body and a body that parsed but failed the guard are distinct
      // failures — report them with the matching detail so triage isn't misled. An empty body
      // under a guard is unparseable too (a guard means a body of shape T is expected).
      throw this.malformedEnvelope(res, `Unparseable JSON response body for ${url}`);
    }

    if (!validate(parsed)) {
      throw this.malformedEnvelope(res, `Unexpected response body shape for ${url}`);
    }

    return parsed;
  }

  private malformedEnvelope(res: Response, detail: string): HttpError {
    return new HttpError({
      type: MALFORMED_RESPONSE_ENVELOPE,
      title: "API response did not match the expected shape",
      status: res.status,
      detail,
      instance: uuidV7(),
      "correlation-id": this.correlationId(res),
    });
  }

  // why: a transport failure (offline / DNS / CORS / server down) rejects fetch
  // with a raw TypeError, not an HttpError — without this, form catch-guards
  // re-throw it as an unhandled rejection and the submit dies silently. status 0
  // is the "no response" sentinel ProblemDisplay renders as "No response"; with
  // no Response there is no X-Correlation-Id to join, so a client v7 is minted.
  private transportError(): HttpError {
    return new HttpError({
      type: NETWORK_ERROR,
      title: "Could not reach the server",
      status: 0,
      detail: "Check your connection and try again.",
      instance: uuidV7(),
      "correlation-id": uuidV7(),
    });
  }

  // why: a request the client gave up on is not "could not reach the server" — the server may
  // well have received and applied it. Naming the budget in the detail is what keeps a triage
  // from reading a timeout as an outage. status 0 for the same reason transportError uses it:
  // there is no response, so there is no status and no X-Correlation-Id to join.
  private timeoutError(timeoutMs: number): HttpError {
    return new HttpError({
      type: REQUEST_TIMEOUT,
      title: "The server did not answer in time",
      status: 0,
      detail: `The request was given up on after ${timeoutMs}ms.`,
      instance: uuidV7(),
      "correlation-id": uuidV7(),
    });
  }

  // why: prefer the server's X-Correlation-Id so the surfaced error joins the same server-log
  // span. Only when the response carries none (a proxy stripped it, or the request never reached
  // the API's correlation-id listener) is a client-side v7 minted — a last resort that, by
  // construction, matches no server log. The ProblemDetails contract requires a string, so
  // omitting the field is not an option.
  private correlationId(res: Response): string {
    return res.headers.get("X-Correlation-Id") ?? uuidV7();
  }

  private resolveUrl(url: string): string {
    // Resolved per call, not in the constructor: the singleton may be built at
    // module-init (no request scope) while the browser/server distinction and
    // the fail-fast env check must only run when an actual fetch is issued.
    const baseUrl = globalThis.window === undefined ? serverApiBase() : browserApiBase();
    const path = url.startsWith("/") ? url : `/${url}`;
    return `${baseUrl}${path}`;
  }

  private toHttpError(res: Response, raw: string): HttpError {
    const parsed = ((): unknown => {
      try {
        return JSON.parse(raw);
      } catch {
        return null;
      }
    })();
    if (isProblemDetails(parsed)) {
      // The answer says what it is written in, which is not always what was asked for: a title with no
      // translation, an API that speaks one language, a page that switched while the request was in flight.
      const stated = parseLocale(res.headers.get("Content-Language"));
      return new HttpError(stated === null ? parsed : receivedIn(parsed, stated));
    }
    return new HttpError({
      type: "about:blank",
      title: `HTTP ${res.status}`,
      status: res.status,
      instance: uuidV7(),
      "correlation-id": this.correlationId(res),
    });
  }
}
