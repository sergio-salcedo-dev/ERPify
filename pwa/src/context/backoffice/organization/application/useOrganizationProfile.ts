"use client";

import { useCallback, useEffect, useRef, useState } from "react";
import { container } from "@/context/shared/dependency-injection/infrastructure/Container";
import { ViewStatus } from "@/context/shared/view-state/domain/ViewState";
import type { ProblemDetails } from "@/context/shared/error/domain/ProblemDetails";
import type { Organization } from "../domain/Organization";
import {
  ORGANIZATION_REPOSITORY_KEY,
  type OrganizationRepository,
} from "../domain/OrganizationRepository";
import { toProblem } from "./toProblem";

export interface OrganizationProfileState {
  state: ViewStatus;
  organization: Organization | null;
  problem: ProblemDetails | null;
  reload: () => void;
}

/**
 * Loads the profile of the organization the signed-in user belongs to. It asks on mount, so a surface that
 * must not ask — a session without the permission — does not mount it.
 */
export function useOrganizationProfile(): OrganizationProfileState {
  const [state, setState] = useState<ViewStatus>(ViewStatus.LOADING);
  const [organization, setOrganization] = useState<Organization | null>(null);
  const [problem, setProblem] = useState<ProblemDetails | null>(null);

  const mountedRef = useRef(true);
  useEffect(() => {
    mountedRef.current = true;
    return () => {
      mountedRef.current = false;
    };
  }, []);

  const load = useCallback(async () => {
    setState(ViewStatus.LOADING);
    setProblem(null);
    try {
      const result = await container
        .get<OrganizationRepository>(ORGANIZATION_REPOSITORY_KEY)
        .profile();
      if (!mountedRef.current) return;
      setOrganization(result);
      setState(ViewStatus.READY);
    } catch (error) {
      if (!mountedRef.current) return;
      setProblem(toProblem(error));
      setState(ViewStatus.ERROR);
    }
  }, []);

  useEffect(() => {
    // eslint-disable-next-line react-hooks/set-state-in-effect
    void load();
  }, [load]);

  return {
    state,
    organization,
    problem,
    reload: () => {
      void load();
    },
  };
}
