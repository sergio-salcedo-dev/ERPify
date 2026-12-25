import { describe, expect, it } from "vitest";
import { documentUploadProblemReason } from "@/context/shared/documents/domain/documentUploadProblemReason";
import type { ProblemDetails } from "@/context/shared/error/domain/ProblemDetails";

function problem(type: string, status: number): ProblemDetails {
  return { type, title: "Server title", status, instance: "i", "correlation-id": "c" };
}

describe("documentUploadProblemReason", () => {
  it.each([
    ["gone", 410, "expired"],
    ["length-required", 411, "length-required"],
    ["content-length-mismatch", 422, "size-changed"],
    ["invalid-filename", 422, "name-refused"],
    ["aborted-upload", 422, "interrupted"],
    ["upload-in-progress", 409, "in-progress"],
    ["idempotency-key-conflict", 409, "clash"],
    ["network-error", 0, "offline"],
    ["request-timeout", 0, "timed-out"],
    ["validation-failed", 422, "size-range"],
    ["rate-limited", 429, "throttled"],
  ] as const)("reads %s (%i) as %s", (type, status, reason) => {
    expect(documentUploadProblemReason(problem(type, status))).toBe(reason);
  });

  it("answers null for a problem these routes do not produce", () => {
    expect(documentUploadProblemReason(problem("bank-account-not-found", 404))).toBeNull();
  });
});
