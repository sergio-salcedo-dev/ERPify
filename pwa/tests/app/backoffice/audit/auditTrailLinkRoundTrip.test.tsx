import { describe, expect, it, vi } from "vitest";
import { renderHook } from "@testing-library/react";
import { auditTrailHrefFor } from "@/context/backoffice/audit/application/recordHistory";
import { useAuditUrlState } from "@/app/backoffice/audit/_lib/auditUrlState";
import { EMPTY_AUDIT_FILTER } from "@/app/backoffice/audit/_lib/auditFilter";
import { toAuditFilters } from "@/app/backoffice/audit/_lib/auditSearchCriteria";

const location = vi.hoisted(() => ({ search: "" }));

vi.mock("next/navigation", () => ({
  useRouter: () => ({ replace: vi.fn() }),
  usePathname: () => "/backoffice/audit",
  useSearchParams: () => new URLSearchParams(location.search),
}));

const RECORD = { resourceType: "BankAccount", resourceId: "0190a001-0000-7000-8000-00000000b001" };

/**
 * The history section's link is only as good as the audit screen's reading of it: the two live in
 * different trees and share no constant, so the link is fed to the screen's own reader here.
 */
describe("the audit-log link of a record's history, read by the audit screen", () => {
  it("arrives as that screen's resource filter, and as the request it sends", () => {
    const href = auditTrailHrefFor(RECORD);
    const [path, query] = href.split("?");
    location.search = query;

    const { result } = renderHook(() => useAuditUrlState());

    expect(path).toBe("/backoffice/audit");
    expect(result.current.filter.resourceType).toBe(RECORD.resourceType);
    expect(result.current.filter.resourceId).toBe(RECORD.resourceId);
    expect(toAuditFilters(result.current.filter)).toEqual([
      { field: "resourceType", operator: "eq", value: RECORD.resourceType },
      { field: "resourceId", operator: "eq", value: RECORD.resourceId },
    ]);
  });
});

describe("an audit link with a value no control can show", () => {
  it.each(["actorType=robot", "correlationId=019f0691-2aeb", "level=loud"])(
    "ignores %s instead of filtering by it unseen",
    (query) => {
      location.search = query;

      const { result } = renderHook(() => useAuditUrlState());

      expect(result.current.filter).toEqual(EMPTY_AUDIT_FILTER);
    },
  );
});
