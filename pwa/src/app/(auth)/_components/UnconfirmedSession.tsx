"use client";

import type { ReactNode } from "react";
import { Button } from "@/components/ui/button";

interface UnconfirmedSessionProps {
  /** Prefix of every `data-testid`: the form this replaces. */
  testIdPrefix: string;
  title: string;
  body: string;
  /** Visible text of the way on. */
  continueText: string;
  /** Its accessible name, when the text alone does not say where it goes. */
  continueLabel?: string;
  onContinue: () => void;
  /** Another way out, under the first. */
  children?: ReactNode;
}

/**
 * The server did what was asked and signed the person in, and the session could not be read back. It stands where the
 * form was: what the form sent is spent, so sending it again would only be refused, and asking once more for the
 * session is what is left to do.
 */
export function UnconfirmedSession({
  testIdPrefix,
  title,
  body,
  continueText,
  continueLabel = continueText,
  onContinue,
  children,
}: Readonly<UnconfirmedSessionProps>) {
  return (
    <div className="space-y-4" data-testid={`${testIdPrefix}__unconfirmed`}>
      <h1 className="text-foreground text-xl font-semibold">{title}</h1>
      <p role="alert" className="text-warning-strong text-sm">
        {body}
      </p>
      <Button
        type="button"
        className="w-full"
        onClick={onContinue}
        aria-label={continueLabel}
        title={continueLabel}
        data-testid={`${testIdPrefix}__continue`}
      >
        {continueText}
      </Button>
      {children}
    </div>
  );
}
