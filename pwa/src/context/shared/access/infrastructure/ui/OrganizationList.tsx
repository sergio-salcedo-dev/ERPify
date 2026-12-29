"use client";

import { useState, type ReactNode } from "react";
import { useTranslations } from "next-intl";
import { Check, ChevronRight } from "lucide-react";
import { Spinner } from "@/components/erpify";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { folded } from "@/context/shared/search/domain/folded";
import type { Membership } from "../../domain/Identity";

/** From this many on, a list is searched rather than read. */
const FILTER_FROM = 9;

/** Sorts "Delegación 2" before "Delegación 10", and accents with their letter, alike in every language. */
function byName({ organizationName }: Membership): string {
  return folded(organizationName).replaceAll(/\d+/g, (digits) => digits.padStart(12, "0"));
}

interface OrganizationListProps {
  memberships: readonly Membership[];
  /** Says which one is in use, and offers it no more. */
  marksCurrent: boolean;
  /** The one being opened: every entry is out of reach meanwhile. */
  opening: Membership | null;
  /** What else is under way, said in the status: every entry is out of reach meanwhile. */
  busyWith?: string | null;
  onChoose: (membership: Membership) => void;
  /** Stands where the list was, for a step the list leads to. What is being opened is still said here. */
  instead?: ReactNode;
}

/**
 * The person's own organizations, to choose one. Names are shown whole: two of them may differ only at the end.
 *
 * An entry out of reach stays focusable (`aria-disabled`, not `disabled`), because disabling the button that was just
 * pressed drops the focus to the page behind.
 *
 * The status region is one and stays through every step, because a region that appears with its words in it is not read.
 */
export function OrganizationList({
  memberships,
  marksCurrent,
  opening,
  busyWith = null,
  onChoose,
  instead = null,
}: Readonly<OrganizationListProps>) {
  const t = useTranslations("shell.organization");
  const [query, setQuery] = useState("");
  const isOutOfReach = opening !== null || busyWith !== null;
  const wanted = folded(query.trim());
  const found = memberships
    .filter((membership) => folded(membership.organizationName).includes(wanted))
    .sort((a, b) => (byName(a) < byName(b) ? -1 : 1));

  const status = (): string => {
    if (opening) return t("switching", { name: opening.organizationName });
    if (busyWith !== null) return busyWith;
    if (instead !== null || wanted === "") return "";
    return found.length === 0
      ? t("none", { query: query.trim() })
      : t("found", { count: found.length });
  };

  return (
    <div className="organization-list flex min-h-0 flex-col gap-3">
      {instead ?? (
        <>
          {memberships.length >= FILTER_FROM ? (
            <Input
              type="text"
              value={query}
              onChange={(event) => setQuery(event.target.value)}
              readOnly={isOutOfReach}
              aria-label={t("filter")}
              placeholder={t("filter")}
              autoComplete="off"
              spellCheck={false}
              data-testid="organization-list__filter"
              className="organization-list__filter shrink-0"
            />
          ) : null}
          <ul
            aria-label={t("list")}
            className="organization-list__items -mx-1 flex min-h-0 flex-col gap-1 overflow-y-auto px-1 py-1"
          >
            {found.map((membership) => (
              <li key={membership.id} className="organization-list__item">
                {marksCurrent && membership.active ? (
                  <div
                    aria-current="true"
                    className="organization-list__current bg-muted flex items-start gap-2 rounded-lg px-2.5 py-2"
                  >
                    <span className="min-w-0 flex-1 font-medium break-words">
                      {membership.organizationName}
                    </span>
                    <span className="text-muted-foreground flex shrink-0 items-center gap-1 text-xs leading-5">
                      <Check className="size-3.5" aria-hidden="true" />
                      {t("current")}
                    </span>
                  </div>
                ) : (
                  <Button
                    type="button"
                    variant="ghost"
                    aria-disabled={isOutOfReach}
                    onClick={() => {
                      if (!isOutOfReach) onChoose(membership);
                    }}
                    data-testid={`organization-list__choose-${membership.id}`}
                    className="organization-list__choose h-auto w-full items-start justify-start gap-2 px-2.5 py-2 text-left whitespace-normal aria-disabled:cursor-not-allowed aria-disabled:opacity-60 any-pointer-coarse:h-auto any-pointer-coarse:min-h-11"
                  >
                    <span className="min-w-0 flex-1 break-words">
                      {membership.organizationName}
                    </span>
                    {opening?.id === membership.id ? (
                      <Spinner className="mt-0.5 shrink-0" />
                    ) : (
                      <ChevronRight
                        className="text-muted-foreground mt-0.5 size-4 shrink-0"
                        aria-hidden="true"
                      />
                    )}
                  </Button>
                )}
              </li>
            ))}
          </ul>
        </>
      )}
      <output
        aria-live="polite"
        data-testid="organization-list__status"
        className="organization-list__status text-muted-foreground shrink-0 text-sm break-words empty:sr-only"
      >
        {status()}
      </output>
    </div>
  );
}
