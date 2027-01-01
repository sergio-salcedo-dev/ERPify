"use client";

import { useEffect, useLayoutEffect, useMemo, useRef, type RefObject } from "react";

interface FocusFallback {
  /** Remembers the focused element, and the ones focused after it, until the change is on screen. */
  hold: () => void;
}

/**
 * Gives the focus somewhere to go when the element that had it leaves the screen: without it the browser
 * drops the focus to `<body>` and the next Tab starts from the top of the page. An element that stays keeps
 * the focus, and a reader who has moved on meanwhile is left where they are.
 *
 * `isRunning` says that the change is still on its way, so that the hold outlives the renders before it. The first
 * render without it is the change itself: whatever leaves the screen after that one is another change's concern.
 *
 * The component that calls this hook has to be the one that renders the change, because that is when the
 * element is looked for. `fallback` needs a `tabIndex`.
 */
export function useFocusFallback(
  fallback: RefObject<HTMLElement | null>,
  isRunning = false,
): FocusFallback {
  const heldRef = useRef<Element | null>(null);

  // The reader may move on while the change is still running, to a control that leaves with it.
  useEffect(() => {
    const follow = (event: FocusEvent): void => {
      if (heldRef.current && event.target instanceof Element) heldRef.current = event.target;
    };
    globalThis.document.addEventListener("focusin", follow);
    return () => globalThis.document.removeEventListener("focusin", follow);
  }, []);

  useLayoutEffect(() => {
    const held = heldRef.current;
    if (held === null) return;
    if (!isRunning || !held.isConnected) heldRef.current = null;
    if (held.isConnected) return;
    const { activeElement, body } = globalThis.document;
    if (activeElement === null || activeElement === body) fallback.current?.focus();
  });

  return useMemo(
    () => ({
      hold: () => {
        heldRef.current = globalThis.document.activeElement;
      },
    }),
    [],
  );
}
