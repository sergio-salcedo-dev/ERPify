"use client";

import { useLayoutEffect, useMemo, useRef, type RefObject } from "react";

interface FocusFallback {
  /** Remembers the focused element, before a change that may take it off the screen. */
  hold: () => void;
  /** Forgets it: whatever leaves the screen from here on is another change's concern. */
  release: () => void;
}

/**
 * Gives the focus somewhere to go when the element that had it leaves the screen: without it the browser
 * drops the focus to `<body>` and the next Tab starts from the top of the page. An element that stays keeps
 * the focus, and a reader who has moved on meanwhile is left where they are.
 *
 * The component that calls this hook has to be the one that renders the change, because that is when the
 * element is looked for. `fallback` needs a `tabIndex`.
 */
export function useFocusFallback(fallback: RefObject<HTMLElement | null>): FocusFallback {
  const heldRef = useRef<Element | null>(null);

  useLayoutEffect(() => {
    if (!heldRef.current || heldRef.current.isConnected) return;
    heldRef.current = null;
    const { activeElement, body } = globalThis.document;
    if (activeElement === null || activeElement === body) fallback.current?.focus();
  });

  return useMemo(
    () => ({
      hold: () => {
        heldRef.current = globalThis.document.activeElement;
      },
      release: () => {
        heldRef.current = null;
      },
    }),
    [],
  );
}
