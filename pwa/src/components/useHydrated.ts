import { useSyncExternalStore } from "react";

const subscribe = () => () => undefined;

/**
 * `true` once hydrated on the client, `false` while rendering on the server. A control whose state
 * lives only in the browser (the chosen theme) renders a neutral placeholder until this flips, so
 * the server markup never mismatches the hydrated one.
 *
 * Built on `useSyncExternalStore`'s server snapshot rather than a `setState` inside an effect,
 * which the React Compiler lint rules forbid. The store never changes, so it subscribes to nothing.
 */
export function useHydrated(): boolean {
  return useSyncExternalStore(
    subscribe,
    () => true,
    () => false,
  );
}
