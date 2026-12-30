import { describe, expect, it } from "vitest";
import { NETWORK_ERROR, REQUEST_TIMEOUT } from "@/context/shared/http-client/domain/HttpClient";
import { isOutcomeUnknown } from "@/context/shared/http-client/domain/isOutcomeUnknown";

describe("isOutcomeUnknown", () => {
  it.each([
    [NETWORK_ERROR, 0, true],
    [REQUEST_TIMEOUT, 0, true],
    ["about:blank", 500, true],
    ["about:blank", 502, true],
    ["about:blank", 504, true],
    ["about:blank", 499, false],
    ["about:blank", 413, false],
    ["about:blank", 0, false],
    ["unhandled-exception", 500, false],
    ["removal-timed-out", 503, false],
    ["erasure-timed-out", 503, false],
  ])("reads %s with %i as %s", (type, status, unknown) => {
    expect(isOutcomeUnknown({ type, title: "", status, instance: "", "correlation-id": "" })).toBe(
      unknown,
    );
  });
});
