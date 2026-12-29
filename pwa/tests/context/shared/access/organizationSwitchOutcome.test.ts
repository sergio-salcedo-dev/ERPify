import { describe, expect, it } from "vitest";
import { mayHaveSwitched } from "@/context/shared/access/domain/organizationSwitchOutcome";

const failed = (status: number, type: string) => ({
  type,
  title: "Refused",
  status,
  instance: "0190a001-0000-7000-8000-000000000001",
  "correlation-id": "0190a001-0000-7000-8000-000000000002",
});

describe("mayHaveSwitched", () => {
  it.each([
    [true, "network-error", 0],
    [true, "request-timeout", 0],
    [true, "about:blank", 503],
    // It never got its turn, so nothing was sent.
    [false, "session-change-busy", 0],
    [false, "membership-not-found", 404],
  ])("answers %s for %s", (expected, type, status) => {
    expect(mayHaveSwitched(failed(status, type))).toBe(expected);
  });
});
