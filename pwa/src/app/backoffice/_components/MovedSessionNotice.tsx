"use client";

import { useEffect, useEffectEvent, useState } from "react";
import { useTranslations } from "next-intl";
import { TriangleAlert } from "lucide-react";
import { Button } from "@/components/ui/button";
import { useSession } from "@/context/shared/access/application/useSession";
import { hasUnsavedWork } from "@/context/shared/navigation/application/unsavedWork";
import { watchCredentialReplacedElsewhere } from "@/context/shared/navigation/infrastructure/credentialReplacement";

/**
 * Follows a session that another tab replaced, without waiting for a click here. Asking for the session again loads the
 * page anew where it moved. With something unsaved on the page that is left to the person: the server refuses to save it
 * from here, but it can still be read and copied.
 */
export function MovedSessionNotice() {
  const t = useTranslations("shell.organization.moved");
  const { revalidate } = useSession();
  const [holds, setHolds] = useState(false);

  const follow = useEffectEvent(() => {
    if (hasUnsavedWork()) setHolds(true);
    else void revalidate();
  });
  useEffect(() => watchCredentialReplacedElsewhere(() => follow()), []);

  if (!holds) return null;
  return (
    <div
      role="alert"
      className="moved-session-notice border-warning/50 bg-warning/10 text-foreground sticky top-14 z-40 flex flex-wrap items-center gap-x-3 gap-y-2 border-b px-4 py-3 text-sm md:top-0 md:px-8"
      data-testid="moved-session-notice"
    >
      <TriangleAlert className="size-4 shrink-0" aria-hidden="true" />
      <div className="min-w-0 flex-1 basis-60">
        <p className="font-medium">{t("title")}</p>
        <p>{t("body")}</p>
      </div>
      <Button
        type="button"
        variant="outline"
        onClick={() => {
          setHolds(false);
          void revalidate();
        }}
        data-testid="moved-session-notice__reload"
      >
        {t("reload")}
      </Button>
    </div>
  );
}
