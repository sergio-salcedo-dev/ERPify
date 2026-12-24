import { describe, expect, it } from "vitest";
import {
  RECORD_HISTORY_PAGE_SIZE,
  auditTrailHrefFor,
  auditedRecord,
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

describe("auditedRecord", () => {
  it("drops the blanks around a resource type, so the check and the request agree on it", () => {
    const record = auditedRecord(" Bank ", BANK_ID);

    expect(record).toEqual({ resourceType: "Bank", resourceId: BANK_ID });
    expect(recordHistoryCriteria(record).filters[0]).toEqual({
      field: "resourceType",
      operator: "eq",
      value: "Bank",
    });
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
    expect(new URLSearchParams(href.split("?")[1]).get("level")).toBeNull();
  });
});
