type Listener = () => void;

/**
 * Whether this page belongs to a session the browser no longer has and stays only because it holds something unsaved.
 * A module and not a React context, because the transport raises it and reaches no provider. It never ends: only another
 * document belongs to the new session.
 */
let held = false;
const listeners = new Set<Listener>();

export function holdMove(): void {
  if (held) return;
  held = true;
  listeners.forEach((listener) => listener());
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

/** Test seam: a fresh document holds nothing. */
export function forgetHeldMove(): void {
  held = false;
  listeners.forEach((listener) => listener());
}
