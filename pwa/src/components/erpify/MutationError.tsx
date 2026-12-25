"use client";

import { useEffect, useRef, type ReactNode } from "react";
import { X } from "lucide-react";
import type { ProblemDetails } from "@/context/shared/error/domain/ProblemDetails";
import { useSurfaceTranslations } from "@/context/shared/i18n/infrastructure/ui/useSurfaceTranslations";
import { cn } from "@/components/cn";
import { Button } from "@/components/ui/button";
import { CopyButton } from "./CopyButton";
import { ProblemDisplay, isProductionEnv } from "./ProblemDisplay";
import { useProblemText, type SurfaceWords } from "./useProblemText";

interface MutationErrorProps {
  /** RFC 9457 envelope from the failed mutation. */
  problem: ProblemDetails;
  /** The owner's own words for it. Absent, the problem speaks for itself. */
  words?: SurfaceWords;
  onDismiss: () => void;
  /** Typed recovery action resolved by the owner (e.g. "Refresh list" for a stale 404). */
  action?: ReactNode;
  /**
   * Move focus to the surface when it appears or another failure replaces it
   * (default). Disable only on showcase surfaces (e.g. the error gallery)
   * where the error is not the outcome of a user action.
   */
  focusOnMount?: boolean;
  testId: string;
  className?: string;
}

/**
 * Persistent mutation-error surface (UX contract «Errores de mutación —
 * superficie persistente», 2026-06-04). Anchored by its owner next to the
 * mutation's origin; stays until dismissed, replaced by a retry, or cleared
 * by a later success — so the user can read the full error, screenshot it,
 * and copy the message, the error code, or the whole payload.
 *
 * Composes `<ProblemDisplay>` (tones, fields, env-aware debug, `role="alert"`
 * announcement) and adds: a dismiss ×, the copy toolbar, and the focus
 * contract — the wrapper takes focus when the error appears (or is replaced)
 * so closing the confirm dialog never strands focus on `<body>`.
 */
export function MutationError({
  problem,
  words,
  onDismiss,
  action,
  focusOnMount = true,
  testId,
  className,
}: Readonly<MutationErrorProps>) {
  const t = useSurfaceTranslations("components");
  const containerRef = useRef<HTMLDivElement>(null);

  // The failure itself, not the object: the same one in other words must not take the focus again.
  const occurrence = `${problem["correlation-id"]} ${problem.instance}`;
  useEffect(() => {
    if (!focusOnMount) return;
    containerRef.current?.focus();
  }, [occurrence, focusOnMount]);

  return (
    <div
      ref={containerRef}
      tabIndex={-1}
      className={cn("mutation-error relative outline-none", className)}
      data-testid={testId}
    >
      <ProblemDisplay
        problem={problem}
        words={words}
        variant="inline"
        className="mutation-error__problem pr-12"
        action={
          <div className="mutation-error__actions flex flex-wrap items-center gap-1.5">
            <CopyToolbar problem={problem} words={words} testId={testId} />
            {action ? <span className="mutation-error__recovery">{action}</span> : null}
          </div>
        }
      />
      <Button
        type="button"
        variant="ghost"
        size="icon-sm"
        onClick={onDismiss}
        className="mutation-error__dismiss absolute top-2 right-2"
        aria-label={t("problem.dismiss")}
        title={t("problem.dismissHint")}
        data-testid={`${testId}__dismiss`}
      >
        <X className="size-3.5" aria-hidden="true" />
        <span className="sr-only">{t("problem.dismiss")}</span>
      </Button>
    </div>
  );
}

function CopyToolbar({
  problem,
  words,
  testId,
}: Readonly<{ problem: ProblemDetails; words?: SurfaceWords; testId: string }>) {
  const t = useSurfaceTranslations("components");
  const text = useProblemText(problem, words);
  const message = [text.title, text.detail].filter(Boolean).join("\n");
  const code = `${problem.type} · ${problem.status}`;

  return (
    <>
      <CopyButton
        value={message}
        variant="ghost"
        label={t("problem.copyMessage")}
        copiedLabel={t("problem.messageCopied")}
        title={t("problem.copyMessageHint")}
        testId={`${testId}__copy-message`}
      />
      <CopyButton
        value={code}
        variant="ghost"
        label={t("problem.copyCode")}
        copiedLabel={t("problem.codeCopied")}
        title={t("problem.copyCodeHint", { code })}
        testId={`${testId}__copy-code`}
      />
      <CopyButton
        value={JSON.stringify(copyableProblem(problem), null, 2)}
        variant="ghost"
        label={t("problem.copyJson")}
        copiedLabel={t("problem.jsonCopied")}
        title={t("problem.copyJsonHint")}
        testId={`${testId}__copy-json`}
      />
    </>
  );
}

/**
 * The copied payload is the problem as the API sent it or as this client minted it, whatever words the screen shows
 * for it: a diagnostic, for whoever investigates.
 * In production builds the `debug` extension is left out, as `<ProblemDisplay>` leaves it out of the screen.
 */
function copyableProblem(problem: ProblemDetails): Record<string, unknown> {
  if (!isProductionEnv()) return problem;
  const { debug: _stripped, ...rest } = problem;
  return rest;
}
