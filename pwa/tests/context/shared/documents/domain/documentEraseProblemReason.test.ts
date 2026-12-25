import { describe, expect, it } from "vitest";
import type { ProblemDetails } from "@/context/shared/error/domain/ProblemDetails";
import { documentEraseProblemReason } from "@/context/shared/documents/domain/documentEraseProblemReason";

function problem(type: string, status: number): ProblemDetails {
  return { type, title: "Server title", status, instance: "i", "correlation-id": "c" };
}

describe("documentEraseProblemReason", () => {
  it.each([
    ["document-not-found", 404, "gone"],
    ["erasure-ledger-unavailable", 503, "not-recorded"],
    ["erasure-outcome-unknown", 503, "may-complete"],
    ["unauthorized", 401, "signed-out"],
    ["forbidden", 403, "denied"],
    ["rate-limited", 429, "throttled"],
  ] as const)("reads %s (%i) as %s", (type, status, reason) => {
    expect(documentEraseProblemReason(problem(type, status))).toBe(reason);
  });

  it.each([
    ["network-error", 0],
    ["request-timeout", 0],
    ["about:blank", 0],
    ["about:blank", 500],
    ["malformed-response-envelope", 200],
    ["about:blank", 502],
    ["about:blank", 503],
    ["about:blank", 504],
  ] as const)("does not claim to know the outcome after %s (%i)", (type, status) => {
    expect(documentEraseProblemReason(problem(type, status))).toBe("unknown");
  });

  it("says the document could not be erased only for a client refusal, a prototype key included", () => {
    expect(documentEraseProblemReason(problem("validation-failed", 422))).toBe("refused");
    expect(documentEraseProblemReason(problem("constructor", 418))).toBe("refused");
  });
});
