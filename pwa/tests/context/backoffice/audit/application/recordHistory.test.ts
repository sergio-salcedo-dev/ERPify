import { describe, expect, it } from "vitest";
import {
  RECORD_HISTORY_PAGE_SIZE,
  auditTrailHrefFor,
  isAddressableRecord,
  recordHistoryCriteria,
} from "@/context/backoffice/audit/application/recordHistory";

const BANK_ID = "0190a001-0000-7000-8000-00000000b001";

describe("recordHistoryCriteria", () => {
  it("narrows the timeline to the record's change rows, newest first", () => {
    expect(recordHistoryCriteria({ resourceType: "Bank", resourceId: BANK_ID })).toEqual({
      filters: [
        { field: "resourceType", operator: "eq", value: "Bank" },
        { field: "resourceId", operator: "eq", value: BANK_ID },
        { field: "level", operator: "eq", value: "change" },
      ],
      sort: { field: "occurredOn", direction: "desc" },
      limit: RECORD_HISTORY_PAGE_SIZE,
    });
  });
});

describe("isAddressableRecord", () => {
  it("accepts a resource type with a UUID", () => {
    expect(isAddressableRecord({ resourceType: "Bank", resourceId: BANK_ID })).toBe(true);
  });

  it.each([
    ["an id that is not a UUID", { resourceType: "Bank", resourceId: "42" }],
    ["an empty id", { resourceType: "Bank", resourceId: "" }],
    ["a blank resource type", { resourceType: " ", resourceId: BANK_ID }],
  ])("refuses %s", (_case, record) => {
    expect(isAddressableRecord(record)).toBe(false);
  });
});

describe("auditTrailHrefFor", () => {
  it("links to the audit screen filtered by the record, under the names that screen reads", () => {
    const href = auditTrailHrefFor({ resourceType: "Bank", resourceId: BANK_ID });

    expect(href).toBe(`/backoffice/audit?resourceType=Bank&resourceId=${BANK_ID}`);
  });

  it("percent-encodes a resource type so it cannot add a parameter of its own", () => {
    const href = auditTrailHrefFor({ resourceType: "Bank&level=security", resourceId: BANK_ID });

    expect(href).toBe(
      `/backoffice/audit?resourceType=Bank%26level%3Dsecurity&resourceId=${BANK_ID}`,
    );
    expect(new URLSearchParams(href?.split("?")[1]).get("level")).toBeNull();
  });

  it("builds no link for an id that is not a UUID", () => {
    expect(
      auditTrailHrefFor({ resourceType: "Bank", resourceId: "javascript:alert(1)" }),
    ).toBeNull();
  });
});
