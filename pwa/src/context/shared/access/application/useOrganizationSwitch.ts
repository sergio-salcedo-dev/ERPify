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
import { loadForMovedSession } from "@/context/shared/navigation/infrastructure/movedSession";
import type { Membership } from "../domain/Identity";
import type { SessionsRepository } from "../domain/SessionsRepository";
import { useSession } from "./useSession";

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
 * After a refusal, or no answer, the claim is released FIRST and then the session is asked for again. If another tab
 * moved it, the page has to be free to load again. If the request whose answer was lost moved it, the cookie of the new
 * session was lost with the answer: the browser holds none, and the person signs in again.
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
      await container.get<SessionsRepository>("SessionsRepository").switchOrganization(chosen);
    } catch (error) {
      releaseDeparture();
      const refusal = problemOf(error);
      setPhase(SwitchPhase.IDLE);
      setTarget(null);
      if (refusal.status === HttpStatus.UNAUTHORIZED) {
        // The session is over, and what was unsaved was given up to come here: nothing keeps the page.
        loadForMovedSession(() => void revalidate());
        return;
      }
      setProblem(refusal);
      await revalidate();
      return;
    }
    load();
  };

  return { phase, target, problem, switchTo, load, dismissProblem: () => setProblem(null) };
}
