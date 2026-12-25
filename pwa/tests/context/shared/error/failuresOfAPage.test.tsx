import { beforeEach, describe, expect, it, vi } from "vitest";
import { screen } from "@testing-library/react";
import { ProblemDisplay } from "@/components/erpify";
import { useAuditEventDetail } from "@/context/backoffice/audit/application/useAuditEventDetail";
import { useAuditTimeline } from "@/context/backoffice/audit/application/useAuditTimeline";
import { useRecordHistory } from "@/context/backoffice/audit/application/useRecordHistory";
import type { AuditTimelineCriteria } from "@/context/backoffice/audit/domain/AuditTimelineRepository";
import { useOrganizationMembers } from "@/context/backoffice/organization/application/useOrganizationMembers";
import { useOrganizationProfile } from "@/context/backoffice/organization/application/useOrganizationProfile";
import { useMySessions } from "@/context/shared/access/application/useMySessions";
import { useRecoverySecret } from "@/context/shared/access/application/useRecoverySecret";
import { container } from "@/context/shared/dependency-injection/infrastructure/Container";
import type { ProblemDetails } from "@/context/shared/error/domain/ProblemDetails";
import { Locale } from "@/context/shared/i18n/domain/Locale";
import { telemetry } from "@/context/shared/observability/infrastructure";
import { renderWithIntl } from "../../../_intl";

const CRITERIA: AuditTimelineCriteria = {
  filters: [],
  sort: { field: "occurredOn", direction: "desc" },
  limit: 25,
};
const RECORD = { resourceType: "Bank", resourceId: "b1" };
const CAUSE = new Error("x is not a function");

const useTimelineProblem = () =>
  useAuditTimeline({ criteria: CRITERIA, hasActiveFilter: false }).problem;
const useEntryProblem = () => useAuditEventDetail("e1").problem;
const useHistoryProblem = () => useRecordHistory(RECORD).problem;
const useSessionsProblem = () => useMySessions().problem;
const useRecoveryProblem = () => useRecoverySecret().problem;
const useOrganizationProblem = () => useOrganizationProfile().problem;
const useMembersProblem = () => useOrganizationMembers(25).problem;

const READS: readonly (readonly [string, () => ProblemDetails | null])[] = [
  ["the audit timeline", useTimelineProblem],
  ["an audit entry", useEntryProblem],
  ["the history of a record", useHistoryProblem],
  ["the sessions", useSessionsProblem],
  ["the recovery secret", useRecoveryProblem],
  ["the organization", useOrganizationProblem],
  ["the members", useMembersProblem],
];

function Shown({ useProblem }: Readonly<{ useProblem: () => ProblemDetails | null }>) {
  const problem = useProblem();
  return problem === null ? null : <ProblemDisplay problem={problem} />;
}

describe("a read that fails on an error that is no answer of the API", () => {
  beforeEach(() => {
    vi.restoreAllMocks();
    vi.spyOn(telemetry, "error").mockImplementation(() => {});
    vi.spyOn(container, "get").mockImplementation(() => {
      throw CAUSE;
    });
  });

  it.each(READS)(
    "of %s is told in the reader's words, its cause sent to telemetry once",
    async (_name, useProblem) => {
      renderWithIntl(<Shown useProblem={useProblem} />, Locale.ES);

      expect(await screen.findByText("Error inesperado")).toHaveAttribute("lang", "es");
      expect(screen.getByText(/Recárgala e inténtalo de nuevo/)).toBeInTheDocument();
      expect(screen.queryByText(/is not a function/)).toBeNull();
      expect(telemetry.error).toHaveBeenCalledTimes(1);
      expect(telemetry.error).toHaveBeenCalledWith(expect.any(String), {
        scope: "error:page",
        cause: CAUSE,
      });
    },
  );
});
