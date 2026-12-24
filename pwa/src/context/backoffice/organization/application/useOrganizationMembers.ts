"use client";

import { useCallback, useEffect, useRef, useState } from "react";
import { container } from "@/context/shared/dependency-injection/infrastructure/Container";
import { ViewStatus } from "@/context/shared/view-state/domain/ViewState";
import type { ProblemDetails } from "@/context/shared/error/domain/ProblemDetails";
import type { PaginationLinks } from "@/context/shared/search/domain";
import type { OrganizationMember } from "../domain/OrganizationMember";
import {
  ORGANIZATION_REPOSITORY_KEY,
  type OrganizationRepository,
} from "../domain/OrganizationRepository";
import { toProblem } from "./toProblem";

export interface OrganizationMembersState {
  state: ViewStatus;
  members: OrganizationMember[];
  problem: ProblemDetails | null;
  pageSize: number;
  setPageSize: (next: number) => void;
  hasPrev: boolean;
  hasNext: boolean;
  goPrev: () => void;
  goNext: () => void;
  reload: () => void;
}

const NO_LINKS: PaginationLinks = { next: null, prev: null };

/**
 * Read-only keyset list of the organization's members. Two load paths: the first page of the list (a plain
 * query for `pageSize` rows) and a verbatim follow of a server-issued link. A monotonic request token keeps a
 * slow response from overwriting a newer one, changing the page size returns to the first page (a link is
 * only valid for the page size it was issued under), and a followed link that answers with no rows returns to
 * the first page too.
 *
 * It asks on mount, so a surface that must not ask — a session without the permission — does not mount it.
 */
export function useOrganizationMembers(initialPageSize: number): OrganizationMembersState {
  const [state, setState] = useState<ViewStatus>(ViewStatus.LOADING);
  const [members, setMembers] = useState<OrganizationMember[]>([]);
  const [links, setLinks] = useState<PaginationLinks>(NO_LINKS);
  const [problem, setProblem] = useState<ProblemDetails | null>(null);
  const [pageSize, setPageSizeState] = useState(initialPageSize);
  // The link that produced the current view, or null for the first page.
  const [activeLink, setActiveLink] = useState<string | null>(null);

  const mountedRef = useRef(true);
  useEffect(() => {
    mountedRef.current = true;
    return () => {
      mountedRef.current = false;
    };
  }, []);

  const seqRef = useRef(0);

  const load = useCallback(async () => {
    const seq = ++seqRef.current;
    setState(ViewStatus.LOADING);
    setProblem(null);
    try {
      const repository = container.get<OrganizationRepository>(ORGANIZATION_REPOSITORY_KEY);
      const page =
        activeLink === null
          ? await repository.members(pageSize)
          : await repository.followMembers(activeLink);
      if (!mountedRef.current || seq !== seqRef.current) return;
      if (page.items.length === 0 && activeLink !== null) {
        // The page a link pointed at emptied since the link was issued (members were removed). An empty
        // state there would strand the reader with no pagination to leave by, so the list starts over.
        setActiveLink(null);
        return;
      }
      setMembers(page.items);
      setLinks(page.links);
      setState(page.items.length === 0 ? ViewStatus.EMPTY : ViewStatus.READY);
    } catch (error) {
      if (!mountedRef.current || seq !== seqRef.current) return;
      setProblem(toProblem(error));
      setState(ViewStatus.ERROR);
    }
  }, [activeLink, pageSize]);

  useEffect(() => {
    // eslint-disable-next-line react-hooks/set-state-in-effect
    void load();
  }, [load]);

  const follow = (link: string | null): void => {
    if (link !== null) setActiveLink(link);
  };

  return {
    state,
    members,
    problem,
    pageSize,
    setPageSize: (next: number) => {
      setActiveLink(null);
      setPageSizeState(next);
    },
    hasPrev: links.prev !== null,
    hasNext: links.next !== null,
    goPrev: () => follow(links.prev),
    goNext: () => follow(links.next),
    reload: () => {
      void load();
    },
  };
}
