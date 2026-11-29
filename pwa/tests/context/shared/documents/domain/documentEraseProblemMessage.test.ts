import { describe, expect, it } from "vitest";
import type { ProblemDetails } from "@/context/shared/error/domain/ProblemDetails";
import { documentEraseProblemMessage } from "@/context/shared/documents/domain/documentEraseProblemMessage";

function problem(
  type: string,
  status: number,
  extra: Record<string, unknown> = {},
): ProblemDetails {
  return { type, title: "Server title", status, instance: "i", "correlation-id": "c", ...extra };
}

describe("documentEraseProblemMessage", () => {
  it("says a ledger outage erased nothing and may be retried", () => {
    expect(documentEraseProblemMessage(problem("erasure-ledger-unavailable", 503))).toBe(
      "The erasure could not be recorded, so nothing was erased. Try again.",
    );
  });

  it("does not claim an unknown outcome failed, and asks to check before retrying", () => {
    const message = documentEraseProblemMessage(problem("erasure-outcome-unknown", 503));
    expect(message).toMatch(/not known whether the document was erased/);
    expect(message).toMatch(/list has been reloaded/);
    expect(message).toMatch(/check the document before trying again/);
  });

  it("treats a lost connection, a timeout, any 5xx and an unplaced failure as unknown", () => {
    for (const p of [
      problem("network-error", 0),
      problem("request-timeout", 0),
      problem("about:blank", 0),
      problem("about:blank", 500),
      problem("malformed-response-envelope", 200),
      problem("about:blank", 502),
      problem("about:blank", 503),
      problem("about:blank", 504),
    ]) {
      expect(documentEraseProblemMessage(p)).toMatch(/not known whether the document was erased/);
    }
  });

  it("names a vanished document, the session, the permission and a spent proof budget", () => {
    expect(documentEraseProblemMessage(problem("document-not-found", 404))).toBe(
      "This document no longer exists. The list has been reloaded.",
    );
    expect(documentEraseProblemMessage(problem("unauthorized", 401))).toMatch(/session/);
    expect(documentEraseProblemMessage(problem("forbidden", 403))).toBe(
      "You do not have permission to erase documents.",
    );
    expect(documentEraseProblemMessage(problem("rate-limited", 429))).toBe(
      "Too many password attempts. The limit is shared with every other check of your password. Wait a few minutes before trying again.",
    );
  });

  it("waits as long as the server says when the proof budget is spent", () => {
    expect(
      documentEraseProblemMessage(problem("rate-limited", 429, { retryAfterSeconds: 90 })),
    ).toMatch(
      /shared with every other check of your password\. Wait 90 seconds before trying again\.$/,
    );
    expect(
      documentEraseProblemMessage(problem("rate-limited", 429, { retryAfterSeconds: 1 })),
    ).toMatch(/Wait 1 second before/);
  });

  it("says the document could not be erased only for a client refusal, a prototype key included", () => {
    expect(documentEraseProblemMessage(problem("validation-failed", 422))).toBe(
      "The document could not be erased.",
    );
    expect(documentEraseProblemMessage(problem("constructor", 418))).toBe(
      "The document could not be erased.",
    );
  });
});
