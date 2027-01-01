"use client";

import { useCallback, useEffect, useRef, useState } from "react";
import { container } from "@/context/shared/dependency-injection/infrastructure/Container";
import { isDeadCursor } from "@/context/shared/search/application/isDeadCursor";
import { ViewStatus } from "@/context/shared/view-state/domain/ViewState";
import { problemOf } from "@/context/shared/error/infrastructure/problemOf";
import type { ProblemDetails } from "@/context/shared/error/domain/ProblemDetails";
import type { PaginationLinks } from "@/context/shared/search/domain";
import type { OrganizationMember } from "../domain/OrganizationMember";
import {
  ORGANIZATION_REPOSITORY_KEY,
  type OrganizationRepository,
} from "../domain/OrganizationRepository";

export interface OrganizationMembersState {
  state: ViewStatus;
  /** True while the rows on screen are the ones another page is about to replace. */
  turning: boolean;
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
 * query for `pageSize` rows) and a verbatim follow of a server-issued link.
 *
 * - A monotonic request token keeps a slow response from overwriting a newer one.
 * - Changing the page size returns to the first page: a link is only valid for the size it was issued under.
 * - A page turn keeps the rows on screen until the next page arrives, so the table and its pagination are not
 *   unmounted under the reader; the control they pressed keeps the focus while another page follows it.
 * - Only the links say whether there is more. A page may hold fewer rows than asked for, or none, while a
 *   `next` or `prev` link exists; it is shown with its pagination. A followed page with no rows and no links
 *   has nowhere to go, so the list starts over.
 * - A followed link whose cursor the API refuses is dead for good, so the list starts over by itself; the first
 *   page carries no cursor, so that happens once. After any other failed follow, retrying returns to the first
 *   page too.
 *
 * It asks on mount, so a surface that must not ask — a session without the permission — does not mount it.
 */
export function useOrganizationMembers(initialPageSize: number): OrganizationMembersState {
  const [state, setState] = useState<ViewStatus>(ViewStatus.LOADING);
  const [members, setMembers] = useState<OrganizationMember[]>([]);
  const [links, setLinks] = useState<PaginationLinks>(NO_LINKS);
  const [problem, setProblem] = useState<ProblemDetails | null>(null);
  const [turning, setTurning] = useState(false);
  const [pageSize, setPageSize] = useState(initialPageSize);
  // The link that produced the current view, or null for the first page.
  const [activeLink, setActiveLink] = useState<string | null>(null);

  const seqRef = useRef(0);

  const load = useCallback(async () => {
    const seq = ++seqRef.current;
    setState((current) => (current === ViewStatus.READY ? ViewStatus.READY : ViewStatus.LOADING));
    setProblem(null);
    setTurning(true);
    try {
      const repository = container.get<OrganizationRepository>(ORGANIZATION_REPOSITORY_KEY);
      const page =
        activeLink === null
          ? await repository.members(pageSize)
          : await repository.followMembers(activeLink);
      if (seq !== seqRef.current) return;
      const leadsSomewhere = page.links.next !== null || page.links.prev !== null;
      if (page.items.length === 0 && !leadsSomewhere && activeLink !== null) {
        setActiveLink(null);
        return;
      }
      setTurning(false);
      setMembers(page.items);
      setLinks(page.links);
      setState(page.items.length === 0 && !leadsSomewhere ? ViewStatus.EMPTY : ViewStatus.READY);
    } catch (error) {
      if (seq !== seqRef.current) return;
      if (activeLink !== null && isDeadCursor(error)) {
        setActiveLink(null);
        return;
      }
      setTurning(false);
      setProblem(problemOf(error));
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
    turning,
    members,
    problem,
    pageSize,
    setPageSize: (next: number) => {
      setActiveLink(null);
      setPageSize(next);
    },
    hasPrev: links.prev !== null,
    hasNext: links.next !== null,
    goPrev: () => follow(links.prev),
    goNext: () => follow(links.next),
    reload: () => {
      if (activeLink === null) {
        void load();
        return;
      }
      setActiveLink(null);
    },
  };
}
