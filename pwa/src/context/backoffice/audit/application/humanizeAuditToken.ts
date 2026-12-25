const ROUTE_PREFIX = "ROUTE_";

/**
 * Spells out an audit `action` token as words: `BACKOFFICE_BANK_SEARCH` → `Backoffice Bank Search`, with the
 * access log's `ROUTE_` prefix dropped.
 *
 * It is what a token with no name of its own reads as, so an unmapped or future one still reads cleanly
 * without a code change. The words are the token's, hence English in every language. The raw token is
 * forensic evidence and is rendered verbatim beside the result, never replaced by it.
 */
export function humanizeAuditAction(action: string): string {
  return titleCase(
    (action.startsWith(ROUTE_PREFIX) ? action.slice(ROUTE_PREFIX.length) : action).split("_"),
  );
}

/** The same for an audit diff `field` key: `legalName` → `Legal Name`, `legal_name` → `Legal Name`. */
export function humanizeAuditField(field: string): string {
  return titleCase(field.replace(/([a-z0-9])([A-Z])/g, "$1 $2").split(/[\s_]+/));
}

function titleCase(words: string[]): string {
  return words
    .filter((word) => word.length > 0)
    .map((word) => word.charAt(0).toUpperCase() + word.slice(1).toLowerCase())
    .join(" ");
}
