import { vi } from "vitest";

/**
 * A cookie jar in place of `document.cookie`, which jsdom keeps for a page served over HTTP and so refuses
 * every `Secure` cookie to. `blocked` drops writes the way a browser does with cookies off: in silence.
 */
export function installCookieJar({ blocked = false, held = "" } = {}) {
  const jar = new Map<string, string>();
  const keep = (pair: string): void => {
    const [name = "", ...value] = pair.trim().split("=");
    if (name) jar.set(name, value.join("="));
  };
  held.split(";").forEach(keep);

  const write = vi.fn<(cookie: string) => void>((cookie) => {
    if (!blocked) keep(cookie.split(";")[0]);
  });
  Object.defineProperty(document, "cookie", {
    configurable: true,
    get: () => [...jar].map(([name, value]) => `${name}=${value}`).join("; "),
    set: write,
  });
  return { write, hold: keep };
}

export function removeCookieJar(): void {
  Reflect.deleteProperty(document, "cookie");
}
