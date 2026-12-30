"use client";

import { useEffect, useId, useRef, useState, type ReactNode } from "react";
import { useTranslations } from "next-intl";
import { Eye } from "lucide-react";
import { Button } from "@/components/ui/button";
import { useSessionGone } from "@/context/shared/navigation/application/useSessionGone";

/**
 * Stands around a credential that is shown once. The page stays after its session ended so that the credential is not
 * lost, with no limit of time, so from then on it is off the screen until somebody asks to see it: `children` is not
 * rendered, and neither is the control that copies it.
 */
export function ConcealedSecret({
  children,
  testId,
}: Readonly<{ children: ReactNode; testId: string }>) {
  const t = useTranslations("profile.concealed");
  const isGone = useSessionGone();
  const [isAskedFor, setIsAskedFor] = useState(false);
  const explanationId = useId();
  const region = useRef<HTMLDivElement>(null);
  const isConcealed = isGone && !isAskedFor;

  // Whichever of the two is replaced may have held the focus, which falls to the page.
  useEffect(() => {
    if (isGone && document.activeElement === document.body) {
      region.current?.focus({ preventScroll: true });
    }
  }, [isGone, isConcealed]);

  return (
    <div ref={region} tabIndex={-1} className="concealed-secret space-y-3 outline-none">
      {isConcealed ? (
        <div className="concealed-secret__cover border-border bg-muted flex flex-wrap items-center gap-3 rounded-md border border-dashed px-3 py-2">
          <p
            id={explanationId}
            className="text-foreground min-w-0 flex-1 basis-60 text-sm leading-relaxed"
          >
            {t("body")}
          </p>
          <Button
            type="button"
            variant="outline"
            size="sm"
            aria-describedby={explanationId}
            onClick={() => setIsAskedFor(true)}
            data-testid={testId}
          >
            <Eye className="size-3.5" aria-hidden="true" />
            {t("show")}
          </Button>
        </div>
      ) : (
        children
      )}
    </div>
  );
}
