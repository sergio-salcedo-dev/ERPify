import { describe, expect, it } from "vitest";
import type { ProblemDetails } from "@/context/shared/error/domain/ProblemDetails";
import { documentEraseProblemMessage } from "@/context/shared/documents/domain/documentEraseProblemMessage";

function problem(type: string, status: number): ProblemDetails {
  return { type, title: "Server title", status, instance: "i", "correlation-id": "c" };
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

  it("treats a lost connection, a timeout and a gateway answer as unknown", () => {
    for (const p of [
      problem("network-error", 0),
      problem("request-timeout", 0),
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
    expect(documentEraseProblemMessage(problem("rate-limited", 429))).toMatch(
      /Too many password attempts/,
    );
  });

  it("falls back for anything else, a prototype key included", () => {
    expect(documentEraseProblemMessage(problem("about:blank", 500))).toBe(
      "The document could not be erased.",
    );
    expect(documentEraseProblemMessage(problem("constructor", 418))).toBe(
      "The document could not be erased.",
    );
  });
});
