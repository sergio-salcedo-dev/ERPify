const STORAGE_KEY = "erpify:credential-replaced";
const ANNOUNCEMENT_KEY = "erpify:credential-replacing";

/**
 * A request sent before the replacement cookie landed can still be answered 401 for as long as
 * the transport's own budget (30 s), so the marker has to outlive that.
 */
export const CREDENTIAL_REPLACEMENT_WINDOW_MS = 30_000;

// Per document: the instant of the last marker this tab already acted on. The marker is shared by
// every tab of the browser, so each tab has to be able to act on it once without consuming it
// for the others.
let actedOn: number | null = null;

// Per document: the last marker of whose replacement this page has seen the outcome, so it is not asked about again.
let known: number | null = null;

// Per document: the last marker there was when this page last had a session. `undefined` while it has had none.
let livedWith: number | null | undefined;

// Per document: whether the browser was seen to hold another session since this page last had one of its own.
let sawAnother = false;

function readInstant(key: string): number | null {
  try {
    const raw = globalThis.localStorage.getItem(key);
    const at = raw === null ? Number.NaN : Number(raw);
    return Number.isFinite(at) ? at : null;
  } catch {
    return null;
  }
}

function writeInstant(key: string, at: number | null): void {
  try {
    if (at === null) globalThis.localStorage.removeItem(key);
    else globalThis.localStorage.setItem(key, String(at));
  } catch {
    // No storage: the stale tab meets the login screen.
  }
}

/** The last marker any tab left, or `null`. */
export function lastCredentialReplacement(): number | null {
  return readInstant(STORAGE_KEY);
}

/** Says that this page has seen what the browser holds after `mark`, so only a later marker is news to it. */
export function rememberCredentialReplacement(mark: number | null, hasSession: boolean): void {
  known = mark;
  if (hasSession) goOnWith(mark);
}

function goOnWith(mark: number | null): void {
  livedWith = mark;
  sawAnother = false;
}

/** Says that the browser holds another session than the one this page was drawn for. */
export function noteSessionMoved(): void {
  sawAnother = true;
}

/**
 * Whether the page had a session and the browser has held another since, even if it holds none by now. What the page asks
 * for in its query may then belong to an organization the next session is not in.
 */
export function hasSessionMoved(): boolean {
  return sawAnother || isMarkedSinceItsSession();
}

function isMarkedSinceItsSession(): boolean {
  const mark = lastCredentialReplacement();
  return mark !== null && livedWith !== undefined && livedWith !== mark;
}

/**
 * Called by the flows that put another session cookie in this browser while its tabs are open: a password change, a
 * completed reset, a second factor enabled, another organization. The cookie is shared, so a request another tab had in
 * flight with the old one is answered 401, and that is not "the session ended": the marker is what tells the tab.
 *
 * What another tab sends afterwards leaves with the new cookie and the tag of the session it was drawn for. A write, and
 * any request that carries a tag, is then refused as stale with a 409, which loads that tab again, or holds it while it
 * has something unsaved. It happens to somebody of one organization too.
 *
 * Only an instant is written: nothing about who, or why, and nothing a reader could use. Storage
 * that is unavailable (private mode, blocked) degrades to the login screen for a stale tab.
 */
export function markCredentialReplaced(now: number = Date.now()): void {
  known = now;
  goOnWith(now);
  writeInstant(STORAGE_KEY, now);
  writeInstant(ANNOUNCEMENT_KEY, null);
}

export const ReplacementOutcome = {
  DONE: "done",
  REFUSED: "refused",
  /** No answer came: the session may have been replaced, and its cookie lost with the answer. */
  UNKNOWN: "unknown",
} as const;
export type ReplacementOutcome = (typeof ReplacementOutcome)[keyof typeof ReplacementOutcome];

/**
 * Announces a replacement before the request for it leaves, and answers how to say what became of it. The server ends the
 * old session before this browser reads the answer, so another tab can be answered 401 in between: the announcement is
 * what tells that tab it was not an expiry. It is not a marker, so nobody loads a page again for a replacement that is
 * refused.
 */
export function announceCredentialReplacement(
  now: number = Date.now(),
): (outcome: ReplacementOutcome) => void {
  writeInstant(ANNOUNCEMENT_KEY, now);
  return (outcome) => {
    if (outcome === ReplacementOutcome.REFUSED) writeInstant(ANNOUNCEMENT_KEY, null);
    if (outcome === ReplacementOutcome.DONE) markCredentialReplaced();
    // The announcement left beside the marker says that nobody confirmed the replacement. This page does not know what
    // became of it either, so the marker is news to it as to any other.
    if (outcome === ReplacementOutcome.UNKNOWN) writeInstant(STORAGE_KEY, Date.now());
  };
}

/** The latest instant at which a 401 may belong to the session before. */
function lastSign(): number | null {
  const mark = lastCredentialReplacement();
  const announced = readInstant(ANNOUNCEMENT_KEY);
  if (mark === null || announced === null) return mark ?? announced;
  return Math.max(mark, announced);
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
  const markedAt = lastSign();
  if (markedAt === null) return false;
  if (!isInsideWindow(markedAt, now)) return false;
  if (actedOn === markedAt) return false;
  actedOn = markedAt;
  return true;
}

/**
 * Whether the credential was replaced after `answeredAt`: a 401 that arrived then was the session before, however long
 * ago that is by now. It counts as acted on, as {@link takeCredentialReplacement} counts it.
 */
export function credentialReplacedSince(answeredAt: number): boolean {
  const markedAt = lastCredentialReplacement();
  if (markedAt === null || markedAt < answeredAt) return false;
  actedOn = markedAt;
  return true;
}

/** How long a 401 waits for the outcome of a replacement another tab announced. */
export const REPLACEMENT_OUTCOME_WAIT_MS = 3_000;

/**
 * Whether a 401 just received may be the session before a replacement rather than the end of this one. Resolves once the
 * announced replacement has an outcome, or after a short wait, so that asking again is asking with the new cookie.
 */
export async function mayBeTheSessionBefore(now: number = Date.now()): Promise<boolean> {
  const sign = lastSign();
  if (sign === null || !isInsideWindow(sign, now)) return false;
  if (isPending()) await outcomeOrTimeout();
  return true;
}

function isPending(): boolean {
  const announced = readInstant(ANNOUNCEMENT_KEY);
  return announced !== null && announced > (lastCredentialReplacement() ?? 0);
}

function outcomeOrTimeout(): Promise<void> {
  return new Promise((resolve) => {
    const finish = (): void => {
      clearTimeout(timer);
      globalThis.removeEventListener("storage", onStorage);
      resolve();
    };
    const onStorage = (): void => {
      if (!isPending()) finish();
    };
    const timer = setTimeout(finish, REPLACEMENT_OUTCOME_WAIT_MS);
    globalThis.addEventListener("storage", onStorage);
  });
}

/**
 * Whether the last replacement got no answer, so the browser may hold no session for having asked for another.
 *
 * A page that had a session before it and has had none since is still owed the outcome, however long the network takes
 * to come back. For any other page an old marker explains nothing, so there it counts only while it is recent.
 */
export function isReplacementUnconfirmed(now: number = Date.now()): boolean {
  const mark = lastCredentialReplacement();
  const announced = readInstant(ANNOUNCEMENT_KEY);
  if (mark === null || announced === null || announced > mark) return false;
  return isMarkedSinceItsSession() || isInsideWindow(mark, now);
}

/** What makes a tab look: the news itself, and each return of somebody, of the page or of the network. */
const CHANCES = ["storage", "pageshow", "focus", "online"] as const;

/**
 * Calls `follow` for a marker another tab left, now or before this began, until it answers that it knows what became of
 * the session. A tab the browser froze hears no event, and one that wakes without network learns nothing, so each asks
 * again at its next chance.
 */
export function watchCredentialReplacedElsewhere(follow: () => Promise<boolean>): () => void {
  let isAsking = false;
  const look = async (): Promise<void> => {
    const mark = lastCredentialReplacement();
    if (isAsking || mark === null || mark === known) return;
    isAsking = true;
    try {
      if (await follow()) known = mark;
    } finally {
      isAsking = false;
    }
    if (known === mark) await look();
  };
  const onChance = (): void => void look();
  CHANCES.forEach((chance) => globalThis.addEventListener(chance, onChance));
  document.addEventListener("visibilitychange", onChance);
  onChance();
  return () => {
    CHANCES.forEach((chance) => globalThis.removeEventListener(chance, onChance));
    document.removeEventListener("visibilitychange", onChance);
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
  livedWith = undefined;
  sawAnother = false;
  holds = 0;
  deferredReload = null;
}
