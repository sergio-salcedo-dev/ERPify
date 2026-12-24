import { safeHref } from "@/context/shared/navigation/domain/safeHref";

/**
 * Returns a server-issued pagination link unchanged once it is proven to be a path-absolute, same-origin
 * relative URL (e.g. `/api/v1/organization/members?...`), and throws otherwise.
 *
 * A pagination link arrives in a response body and is then requested, so it is untrusted input used as a
 * request target. `safeHref` strips the script-bearing schemes; the leading-slash and origin checks add the
 * same-origin guarantee it does not cover — an absolute URL or a protocol-relative `//host` is refused before
 * any request is made. The link is never parsed for a cursor and never rebuilt.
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
