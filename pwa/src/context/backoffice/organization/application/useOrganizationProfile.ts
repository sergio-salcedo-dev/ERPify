"use client";

import { useCallback, useEffect, useState } from "react";
import { container } from "@/context/shared/dependency-injection/infrastructure/Container";
import { ViewStatus } from "@/context/shared/view-state/domain/ViewState";
import { problemOf } from "@/context/shared/error/infrastructure/problemOf";
import type { ProblemDetails } from "@/context/shared/error/domain/ProblemDetails";
import type { Organization } from "../domain/Organization";
import {
  ORGANIZATION_REPOSITORY_KEY,
  type OrganizationRepository,
} from "../domain/OrganizationRepository";

export interface OrganizationProfileState {
  state: ViewStatus;
  /** True from the first answer on, whatever it was; a later re-read does not take it back. */
  hasAnswered: boolean;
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
  const [hasAnswered, setHasAnswered] = useState(false);
  const [problem, setProblem] = useState<ProblemDetails | null>(null);

  const load = useCallback(async () => {
    setState(ViewStatus.LOADING);
    setProblem(null);
    try {
      const result = await container
        .get<OrganizationRepository>(ORGANIZATION_REPOSITORY_KEY)
        .profile();
      setOrganization(result);
      setState(ViewStatus.READY);
    } catch (error) {
      setProblem(problemOf(error));
      setState(ViewStatus.ERROR);
    } finally {
      setHasAnswered(true);
    }
  }, []);

  useEffect(() => {
    // eslint-disable-next-line react-hooks/set-state-in-effect
    void load();
  }, [load]);

  return {
    state,
    hasAnswered,
    organization,
    problem,
    reload: () => {
      void load();
    },
  };
}
