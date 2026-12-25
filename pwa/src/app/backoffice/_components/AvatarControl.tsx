"use client";

import { useState } from "react";
import { ImageUploadField, type ImageState } from "@/components/erpify";
import { container } from "@/context/shared/dependency-injection/infrastructure/Container";
import { API_ENDPOINTS } from "@/context/shared/http-client/infrastructure/ApiEndpoints";
import {
  IMAGE_UPLOADER_KEY,
  type ImageUploader,
} from "@/context/shared/images/domain/ImageUploader";
import { userAvatarUrl } from "../_lib/userAvatarUrl";
import { UserMonogram } from "./UserAvatar";
import { SurfaceLanguage } from "@/context/shared/i18n/infrastructure/ui/SurfaceLanguage";

interface AvatarControlProps {
  userId: string;
  email: string;
  /** Whether the user holds an avatar; `undefined` when the screen cannot know and the read decides. */
  hasAvatar?: boolean;
  /** Called with what a write left held, never for a read, so a screen can keep what it mirrors current. */
  onHoldsChange?: (holds: boolean) => void;
  testIdPrefix: string;
}

/** What `ImageUploadField` is given as the id: the client never holds the real one. */
const PRESENT = "avatar";

/**
 * The picker of a user's own avatar, shown only to that user. It keeps no image id: whether an
 * avatar is held is a flag, seeded from the row when the screen has one and otherwise settled by
 * the first read of the owner route (a 404 means none). A write bumps a revision that is part of
 * the preview's URL, so replaced bytes served `no-store` at one path are fetched afresh.
 */
export function AvatarControl({
  userId,
  email,
  hasAvatar,
  onHoldsChange,
  testIdPrefix,
}: Readonly<AvatarControlProps>) {
  const [holds, setHolds] = useState<boolean | null>(hasAvatar ?? null);
  const [revision, setRevision] = useState(0);

  // Resolved when a write happens, not on render.
  const uploader = () => container.get<ImageUploader>(IMAGE_UPLOADER_KEY);

  function settleFromPreview(state: ImageState): void {
    if (holds === null && state !== "loading") setHolds(state === "loaded");
  }

  return (
    <SurfaceLanguage lang="en" className="contents">
      <ImageUploadField
        imageId={holds === true ? PRESENT : null}
        src={holds === false ? null : userAvatarUrl(userId, revision)}
        placeholder={<UserMonogram email={email} />}
        onPreviewStateChange={settleFromPreview}
        onImageChange={(next) => {
          setHolds(next !== null);
          onHoldsChange?.(next !== null);
          if (next !== null) setRevision((current) => current + 1);
        }}
        onUpload={(file) =>
          uploader().upload(API_ENDPOINTS.BACKOFFICE.USERS.AVATAR_SET(userId), file)
        }
        onRemove={() => uploader().remove(API_ENDPOINTS.BACKOFFICE.USERS.AVATAR_REMOVE(userId))}
        label="Avatar"
        testIdPrefix={testIdPrefix}
      />
    </SurfaceLanguage>
  );
}
