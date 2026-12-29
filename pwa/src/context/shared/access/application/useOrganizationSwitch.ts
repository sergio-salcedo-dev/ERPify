"use client";

import { useState } from "react";
import { container } from "@/context/shared/dependency-injection/infrastructure/Container";
import type { ProblemDetails } from "@/context/shared/error/domain/ProblemDetails";
import { problemOf } from "@/context/shared/error/infrastructure/problemOf";
import { HttpStatus } from "@/context/shared/http-client/domain/HttpStatus";
import {
  claimDeparture,
  DepartureReason,
  releaseDeparture,
} from "@/context/shared/navigation/application/departure";
import { hardNavigate } from "@/context/shared/navigation/infrastructure/hardNavigate";
import type { Membership } from "../domain/Identity";
import type { SessionsRepository } from "../domain/SessionsRepository";
import { useSession } from "./useSession";

/** How long somebody waits, with the page held, before being told that no answer came. */
const SWITCH_BUDGET_MS = 10_000;

export const SwitchPhase = {
  IDLE: "idle",
  /** Asking the server, or loading the page of the organization it agreed to. */
  SWITCHING: "switching",
  /** The session is in the other organization and this document is still here. */
  STALLED: "stalled",
} as const;
export type SwitchPhase = (typeof SwitchPhase)[keyof typeof SwitchPhase];

export interface OrganizationSwitch {
  phase: SwitchPhase;
  /** Where to, unless idle. */
  target: Membership | null;
  /** Why the last attempt left the person where they were. */
  problem: ProblemDetails | null;
  switchTo: (target: Membership) => Promise<void>;
  /** From {@link SwitchPhase.STALLED}: try to load the destination again. */
  load: () => void;
  dismissProblem: () => void;
}

/**
 * Goes on in another organization, and then loads `destination` as a new document, so nothing of the one left behind
 * survives in memory.
 *
 * The departure is claimed before the server is asked. The switch ends the session that every request in flight was sent
 * under, and their refusals would otherwise start a navigation of their own. Once the server has agreed the claim is
 * never given back: whatever this document shows is of the organization that was left.
 *
 * After a refusal, or no answer, the claim is released FIRST and then the session is asked for again. If it moved all
 * the same, in another tab or by the request whose answer was lost, the page has to be free to load again.
 */
export function useOrganizationSwitch(destination: string): OrganizationSwitch {
  const { revalidate } = useSession();
  const [phase, setPhase] = useState<SwitchPhase>(SwitchPhase.IDLE);
  const [target, setTarget] = useState<Membership | null>(null);
  const [problem, setProblem] = useState<ProblemDetails | null>(null);

  const load = (): void => {
    setPhase(SwitchPhase.SWITCHING);
    hardNavigate(destination, () => setPhase(SwitchPhase.STALLED));
  };

  const switchTo = async (chosen: Membership): Promise<void> => {
    if (!claimDeparture(DepartureReason.ORGANIZATION_SWITCH)) return;
    setProblem(null);
    setTarget(chosen);
    setPhase(SwitchPhase.SWITCHING);
    try {
      await container
        .get<SessionsRepository>("SessionsRepository")
        .switchOrganization(chosen, SWITCH_BUDGET_MS);
    } catch (error) {
      releaseDeparture();
      const refusal = problemOf(error);
      setPhase(SwitchPhase.IDLE);
      setTarget(null);
      // The session is over: the check below sends the person to sign in, which says it better.
      if (refusal.status !== HttpStatus.UNAUTHORIZED) setProblem(refusal);
      await revalidate();
      return;
    }
    load();
  };

  return { phase, target, problem, switchTo, load, dismissProblem: () => setProblem(null) };
}
