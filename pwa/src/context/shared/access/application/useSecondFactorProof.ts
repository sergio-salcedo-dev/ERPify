"use client";

import { useCallback, useContext, useEffect, useRef, useState } from "react";
import { AuthContext } from "../infrastructure/ui/AuthProvider";
import { SecondFactorProblemType } from "../domain/SecondFactor";

/** What a re-proving form needs to know about the caller's second factor. */
export interface SecondFactorProof {
  /** Whether the form shows the code field and refuses to send without a code. */
  asksForCode: boolean;
  /**
   * Called once the server answered `invalid-second-factor-code`: that answer proves the caller holds an enabled
   * factor, so the session is corrected (every other re-proving form asks from then on) and this form asks whatever
   * the session said. It covers a factor enabled in another tab after this one read `/me`, which would otherwise
   * leave a form that can never succeed and gives no field to type the code into.
   */
  demandCode: () => void;
}

/** True for the refusal a re-proof gives a missing or refused code, after the password verified. */
export function isInvalidSecondFactorCode(problem: { type: string }): boolean {
  return problem.type === SecondFactorProblemType.INVALID_CODE;
}

/**
 * Every write that re-proves the caller's password — the credential change, the recovery secret, the factor's own
 * routes, the administrative writes and erasures — also needs the code of the caller's enabled factor, after the
 * password (owner, 2026-11-29). `/me` says whether the caller holds one (`Identity.secondFactorEnabled`), so the form
 * asks up front instead of spending a unit of the shared password-proof budget on a request it knows will be refused.
 *
 * Read from the context without requiring it: outside a session provider the form asks only once the server does.
 */
export function useSecondFactorProof(): SecondFactorProof {
  const auth = useContext(AuthContext);
  const override = auth?.override;
  const [demanded, setDemanded] = useState(false);
  const demandCode = useCallback(() => {
    setDemanded(true);
    override?.({ user: { secondFactorEnabled: true } });
  }, [override]);

  return {
    asksForCode: demanded || auth?.session?.user.secondFactorEnabled === true,
    demandCode,
  };
}

/**
 * Moves the focus to the code field when it APPEARS — the server asked for a code the form did not show — and never
 * on mount, where a form that asks from the start must not pull the focus off whatever the user was doing.
 */
export function useFocusCodeWhenAsked(asksForCode: boolean, focus: () => void): void {
  const previous = useRef(asksForCode);
  useEffect(() => {
    if (asksForCode && !previous.current) focus();
    previous.current = asksForCode;
  }, [asksForCode, focus]);
}
