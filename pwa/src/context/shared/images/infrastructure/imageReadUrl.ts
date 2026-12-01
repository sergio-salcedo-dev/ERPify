import { safeHref } from "@/context/shared/navigation/domain/safeHref";
import { API_ENDPOINTS } from "@/context/shared/http-client/infrastructure/ApiEndpoints";

function apiBase(): string {
  return (process.env.NEXT_PUBLIC_API_BASE_URL?.trim() ?? "").replace(/\/$/, "");
}

/**
 * The URL an `<img>` loads an image from: the shared read route plus the id, which is a cache key
 * and a presence flag, never a URL the API hands over. `null` when no id is held or the composed
 * value fails {@link safeHref}, so a caller renders its placeholder rather than an empty `src`.
 */
export function imageReadUrl(imageId: string | null | undefined): string | null {
  if (typeof imageId !== "string" || imageId.trim() === "") return null;
  return safeUrl(`${apiBase()}${API_ENDPOINTS.IMAGES.GET(imageId)}`);
}

/**
 * The URL of an image its owner serves at its own path, for a consumer whose bytes are not
 * readable by id. The `revision` is a cache key and never an id: a path serving `no-store` bytes
 * stays the same when they change, so a consumer bumps the revision after a write to give the
 * `<img>` a URL it has not loaded. `null` under the same rule as {@link imageReadUrl}.
 */
export function ownerImageReadUrl(path: string, revision = 0): string | null {
  const suffix = revision > 0 ? `?v=${revision}` : "";
  return safeUrl(`${apiBase()}${path}${suffix}`);
}

function safeUrl(candidate: string): string | null {
  const url = safeHref(candidate, "");
  return url === "" ? null : url;
}
