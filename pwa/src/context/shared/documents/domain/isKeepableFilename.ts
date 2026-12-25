/**
 * The cheap half of the API's `OriginalFilename` rules, checked before anything is declared so a name
 * certain to be refused (`invalid-filename`) costs no upload. Mirrored: well-formed UTF-16 (a lone
 * surrogate cannot be percent-encoded at all), already in NFC, 1 to 255 bytes of UTF-8, not blank
 * once whitespace is trimmed, and no control (Cc), surrogate (Cs), private-use (Co), line or
 * paragraph separator (Zl, Zp) or format character (Cf) other than the zero-width joiner and
 * non-joiner. Not mirrored: unassigned code points (Cn) — which ones are unassigned depends on the
 * Unicode version of the engine, and a browser ahead of or behind the server's ICU would disagree.
 * The server stays the authority.
 */
const MAX_FILENAME_BYTES = 255;

const REFUSED_CODE_POINT = /[\p{Cc}\p{Co}\p{Zl}\p{Zp}]|(?![\u200C\u200D])\p{Cf}/u;

function isWellFormed(value: string): boolean {
  try {
    encodeURIComponent(value);
    return true;
  } catch {
    return false;
  }
}

/** True for a name the server may keep; a refusal has one meaning, so it carries no reason. */
export function isKeepableFilename(name: string): boolean {
  if (name === "" || !isWellFormed(name)) return false;
  if (name.normalize("NFC") !== name) return false;
  const bytes = new TextEncoder().encode(name).length;
  if (bytes > MAX_FILENAME_BYTES) return false;
  if (name.trim() === "") return false;
  if (REFUSED_CODE_POINT.test(name)) return false;
  return true;
}
