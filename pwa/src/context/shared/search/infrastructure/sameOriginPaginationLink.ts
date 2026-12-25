import { safeHref } from "@/context/shared/navigation/domain/safeHref";

/**
 * Returns a server-issued pagination link once it is proven to stay on this origin, and throws otherwise.
 *
 * A pagination link arrives in a response body and is then requested, so it is untrusted input used as a
 * request target. What is accepted is any path-absolute URL that resolves to the same origin — the guard does
 * not know which route issued the link, so it does not pin the path — with surrounding whitespace trimmed.
 * What is refused: an empty link, a script-bearing scheme (`safeHref`), anything that does not start with a
 * single `/` (an absolute URL in any letter case, a relative path, a protocol-relative `//host`), and a path
 * the URL parser would read as another host (`/\\host`, or a `/` followed by a tab or newline and a second
 * `/`). The link is never parsed for a cursor and never rebuilt.
 */
export function sameOriginPaginationLink(link: string): string {
  const safe = safeHref(link, "");
  if (safe === "" || !safe.startsWith("/") || safe.startsWith("//")) {
    throw new Error("Refusing to follow a non-relative pagination link.");
  }
  const sentinel = "https://pagination.invalid";
  if (new URL(safe, sentinel).origin !== sentinel) {
    throw new Error("Refusing to follow a cross-origin pagination link.");
  }
  return safe;
}
