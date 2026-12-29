const STORAGE_KEY = "erpify:credential-replaced";

/**
 * A request sent before the replacement cookie landed can still be answered 401 for as long as
 * the transport's own budget (30 s), so the marker has to outlive that.
 */
export const CREDENTIAL_REPLACEMENT_WINDOW_MS = 30_000;

// Per document: the instant of the last marker this tab already acted on. The marker is shared by
// every tab of the browser, so each tab has to be able to act on it once without consuming it
// for the others.
let actedOn: number | null = null;

// Per document: the last marker it knows of, so it can tell another tab's from its own and from an old one.
let known: number | null = null;

function readMark(): number | null {
  try {
    const raw = globalThis.localStorage.getItem(STORAGE_KEY);
    const markedAt = raw === null ? Number.NaN : Number(raw);
    return Number.isFinite(markedAt) ? markedAt : null;
  } catch {
    return null;
  }
}

/**
 * Called by the flows that replace the session under every tab: change password, complete a reset, enable a second
 * factor, and go on in another organization. Each ends the session in use and mints a new one onto the requesting tab. The cookie is shared, so
 * every other tab keeps working with the new one — except for requests that were already in flight
 * with the old one, whose 401 is not "the session ended".
 *
 * Only an instant is written: nothing about who, or why, and nothing a reader could use. Storage
 * that is unavailable (private mode, blocked) degrades to the previous behaviour.
 */
export function markCredentialReplaced(now: number = Date.now()): void {
  known = now;
  try {
    globalThis.localStorage.setItem(STORAGE_KEY, String(now));
  } catch {
    // No storage: the stale tab meets the login screen, as it did before this existed.
  }
}

/**
 * Bounded on both sides. A marker dated after `now` — a clock stepped back, a value written by hand —
 * gives a negative age, and read as "recent" it would stay recent for as long as the clock takes to
 * catch up: 401s swallowed under a hold, or a dead session reloading in a loop without one.
 */
function isInsideWindow(markedAt: number, now: number): boolean {
  const age = now - markedAt;
  return age >= 0 && age <= CREDENTIAL_REPLACEMENT_WINDOW_MS;
}

/**
 * True once per marker per document, and only while the marker is recent. A tab acting on a stale
 * marker would turn an unrelated session expiry into a reload instead of the login screen, so
 * the window is the whole condition; acting once keeps a document that keeps getting 401 from
 * reloading in a loop.
 */
export function takeCredentialReplacement(now: number = Date.now()): boolean {
  const markedAt = readMark();
  if (markedAt === null) return false;
  if (!isInsideWindow(markedAt, now)) return false;
  if (actedOn === markedAt) return false;
  actedOn = markedAt;
  return true;
}

/**
 * Calls `onReplaced` once for each marker another tab leaves from now on. A tab in the background hears the storage
 * event; one the browser froze hears nothing, so it looks again when it is shown.
 */
export function watchCredentialReplacedElsewhere(onReplaced: () => void): () => void {
  known = readMark();
  const look = (): void => {
    const mark = readMark();
    if (mark === null || mark === known) return;
    known = mark;
    onReplaced();
  };
  const onStorage = (event: StorageEvent): void => {
    if (event.key === STORAGE_KEY) look();
  };
  globalThis.addEventListener("storage", onStorage);
  globalThis.addEventListener("pageshow", look);
  document.addEventListener("visibilitychange", look);
  return () => {
    globalThis.removeEventListener("storage", onStorage);
    globalThis.removeEventListener("pageshow", look);
    document.removeEventListener("visibilitychange", look);
  };
}

// Per document: how many surfaces are holding the reload, and the reload a 401 asked for while they were.
let holds = 0;
let deferredReload: (() => void) | null = null;

/**
 * Holds the reload a credential replacement triggers, for a surface showing something a reload would destroy and that
 * the user cannot get back — the recovery codes a second-factor activation shows once, on the very activation that
 * replaced the credential. Returns the release; the last release runs the reload a 401 asked for meanwhile, once.
 */
export function holdCredentialReplacementReload(): () => void {
  holds += 1;
  let released = false;
  return () => {
    if (released) return;
    released = true;
    holds -= 1;
    if (holds > 0 || deferredReload === null) return;
    const reload = deferredReload;
    deferredReload = null;
    reload();
  };
}

/** Runs `reload` now, or keeps it for the last release while a surface holds it; answers whether it was kept. */
export function deferCredentialReplacementReload(reload: () => void): boolean {
  if (holds === 0) return false;
  deferredReload = reload;
  return true;
}

/**
 * True while a surface is holding a reload a 401 already asked for AND the replacement that caused it
 * is still recent. Inside that window another 401 can be a request sent under the old cookie, and the
 * reload it is owed is the one already kept. Past it no such request can still be in flight, so a 401
 * means the session itself is gone and has to be treated as one.
 */
export function credentialReplacementReloadIsOwed(now: number = Date.now()): boolean {
  if (deferredReload === null || actedOn === null) return false;
  return isInsideWindow(actedOn, now);
}

/** Test seam: a fresh document has acted on nothing and holds nothing. */
export function resetCredentialReplacementForTests(): void {
  actedOn = null;
  known = null;
  holds = 0;
  deferredReload = null;
}
