"use client";

import { useEffect, useRef, useState } from "react";
import { useTranslations } from "next-intl";
import { TriangleAlert } from "lucide-react";
import { Spinner } from "@/components/erpify";
import { Button } from "@/components/ui/button";
import { useHeldMove } from "@/context/shared/navigation/application/useHeldMove";
import { loadForMovedSession } from "@/context/shared/navigation/infrastructure/movedSession";

/**
 * Says that this page belongs to a session the browser no longer has, while something unsaved keeps it from being loaded
 * again. The server refuses to save it from here, but it can still be read and copied; the person loads the page when
 * they are done, and the notice stays until the document leaves.
 *
 * It may be raised under an open dialog, which hides the rest of the page from a screen reader and keeps the keyboard to
 * itself. So the region is there from the start, because a dialog leaves live regions within reach, it stands above the
 * dialog's backdrop, and it takes the focus from the dialog, but not on the button: somebody typing would press it.
 */
export function MovedSessionNotice() {
  const t = useTranslations("shell.organization.moved");
  const isHeld = useHeldMove();
  const [isLoading, setIsLoading] = useState(false);
  const notice = useRef<HTMLDivElement>(null);

  useEffect(() => {
    if (isHeld && document.activeElement?.closest('[role="dialog"]')) notice.current?.focus();
  }, [isHeld]);

  const load = (): void => {
    if (isLoading) return;
    setIsLoading(true);
    loadForMovedSession(() => setIsLoading(false));
  };

  return (
    <div aria-live="assertive" className="moved-session-notice sticky top-14 z-60 md:top-0">
      {isHeld ? (
        <div
          ref={notice}
          tabIndex={-1}
          className="moved-session-notice__body border-warning/50 bg-card text-foreground flex flex-wrap items-center gap-x-3 gap-y-2 border-b px-4 py-3 text-sm shadow-sm outline-none focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-ring md:px-8"
          data-testid="moved-session-notice"
        >
          <TriangleAlert className="text-warning-strong size-4 shrink-0" aria-hidden="true" />
          <div className="min-w-0 flex-1 basis-60">
            <p className="font-medium">{t("title")}</p>
            <p>{t("body")}</p>
          </div>
          <Button
            type="button"
            variant="outline"
            aria-disabled={isLoading}
            aria-busy={isLoading}
            onClick={load}
            data-testid="moved-session-notice__reload"
            className="moved-session-notice__reload aria-disabled:cursor-progress aria-disabled:opacity-60"
          >
            {isLoading ? <Spinner className="size-3.5" /> : null}
            {t("reload")}
          </Button>
        </div>
      ) : null}
    </div>
  );
}
