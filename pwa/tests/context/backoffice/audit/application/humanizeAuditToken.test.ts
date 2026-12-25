import { describe, expect, it } from "vitest";
import {
  humanizeAuditAction,
  humanizeAuditField,
} from "@/context/backoffice/audit/application/humanizeAuditToken";

describe("humanizeAuditAction", () => {
  it("strips the ROUTE_ prefix and title-cases the rest for route actions", () => {
    expect(humanizeAuditAction("ROUTE_BACKOFFICE_BANK_SEARCH")).toBe("Backoffice Bank Search");
    expect(humanizeAuditAction("ROUTE_BACKOFFICE_AUDIT_TIMELINE_SEARCH")).toBe(
      "Backoffice Audit Timeline Search",
    );
  });

  it("title-cases an unmapped non-route action without dropping anything", () => {
    expect(humanizeAuditAction("SOME_NEW_ACTION")).toBe("Some New Action");
  });

  it("is resilient to empty or odd tokens (the raw token still carries the truth)", () => {
    expect(humanizeAuditAction("")).toBe("");
    expect(humanizeAuditAction("ROUTE_")).toBe("");
    expect(humanizeAuditAction("LOGIN")).toBe("Login");
  });
});

describe("humanizeAuditField", () => {
  it("title-cases an unmapped camelCase field", () => {
    expect(humanizeAuditField("legalName")).toBe("Legal Name");
    expect(humanizeAuditField("taxId")).toBe("Tax Id");
  });

  it("title-cases an unmapped snake_case field", () => {
    expect(humanizeAuditField("legal_name")).toBe("Legal Name");
  });

  it("is resilient to an empty or single-word key (the raw key still carries the truth)", () => {
    expect(humanizeAuditField("")).toBe("");
    expect(humanizeAuditField("reference")).toBe("Reference");
  });
});
