"use client";

import { useCallback } from "react";
import { useSession } from "@/context/shared/access/application/useSession";

/**
 * What a surface hands `AvatarControl` as `onHoldsChange` when the avatar on it is the signed-in user's own:
 * the session learns whether one is held, under a revision that moves on every write, so the top bar — which
 * reads both from the session — requests the bytes just written instead of the URL it already loaded.
 */
export function useOwnAvatarSessionSync(): (holds: boolean) => void {
  const { override } = useSession();

  return useCallback(
    (holds: boolean) => override({ user: { hasAvatar: holds, avatarRevision: Date.now() } }),
    [override],
  );
}
