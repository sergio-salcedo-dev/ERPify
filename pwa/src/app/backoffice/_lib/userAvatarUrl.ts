import { API_ENDPOINTS } from "@/context/shared/http-client/infrastructure/ApiEndpoints";
import { ownerImageReadUrl } from "@/context/shared/images/infrastructure/imageReadUrl";

/**
 * The URL an `<img>` loads a user's avatar from: the owner-scoped route, which answers 404 when
 * the user holds none. The route is the only address the client has, because no image id is ever
 * sent to it. `revision` is bumped after a write so a replaced avatar, served `no-store` at this
 * same path, is a URL the browser has not loaded. `null` when the composed URL is unsafe.
 */
export function userAvatarUrl(userId: string, revision = 0): string | null {
  return ownerImageReadUrl(API_ENDPOINTS.BACKOFFICE.USERS.AVATAR_READ(userId), revision);
}

/**
 * A URL revision derived from a row's `updatedAt`: it changes whenever the user does, an avatar change
 * included, and is `0` (no suffix) for a timestamp that does not parse.
 */
export function revisionOf(updatedAt: string): number {
  const at = Date.parse(updatedAt);
  return Number.isFinite(at) && at > 0 ? at : 0;
}
