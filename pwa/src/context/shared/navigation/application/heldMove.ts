type Listener = () => void;

/**
 * What became of the session this page was drawn for. `gone`: the browser is known not to have it any more. `held`: it
 * is gone, and the page stays only because it holds something unsaved, and says so.
 *
 * A module and not a React context, because the transport raises it and reaches no provider. Both end when the page goes
 * on in the session the browser has, which signing in without leaving the document does.
 */
let gone = false;
let held = false;
const listeners = new Set<Listener>();

function become(next: Readonly<{ gone: boolean; held: boolean }>): void {
  if (gone === next.gone && held === next.held) return;
  ({ gone, held } = next);
  listeners.forEach((listener) => listener());
}

export function noteSessionGone(): void {
  become({ gone: true, held });
}

export function holdMove(): void {
  become({ gone: true, held: true });
}

/** The page has just taken the browser's session, or its lack of one, for its own. */
export function endHeldMove(): void {
  become({ gone: false, held: false });
}

export function isSessionGone(): boolean {
  return gone;
}

export function isMoveHeld(): boolean {
  return held;
}

export function subscribeToHeldMove(listener: Listener): () => void {
  listeners.add(listener);
  return () => {
    listeners.delete(listener);
  };
}
