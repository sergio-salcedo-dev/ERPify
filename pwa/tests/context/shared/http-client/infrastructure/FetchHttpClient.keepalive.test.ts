import { afterEach, beforeEach, describe, expect, it, vi, type MockInstance } from "vitest";
import { FetchHttpClient } from "@/context/shared/http-client/infrastructure/FetchHttpClient";

const URL = "/api/v1/me/preferences";

function ok(): Response {
  return new Response(JSON.stringify({ data: {} }), {
    status: 200,
    headers: { "Content-Type": "application/json" },
  });
}

function sentInit(spy: MockInstance): RequestInit {
  return spy.mock.calls[0][1] as RequestInit;
}

describe("FetchHttpClient keepalive", () => {
  let fetchSpy: MockInstance;

  beforeEach(() => {
    fetchSpy = vi.spyOn(globalThis, "fetch");
  });

  afterEach(() => {
    fetchSpy.mockRestore();
  });

  it("asks the browser to finish a write the caller marked keepalive after the page is gone", async () => {
    fetchSpy.mockResolvedValueOnce(ok());

    await new FetchHttpClient().put(URL, { theme: "dark" }, undefined, { keepalive: true });

    expect(sentInit(fetchSpy).keepalive).toBe(true);
  });

  it("leaves every other write to end with its page", async () => {
    fetchSpy.mockResolvedValueOnce(ok());

    await new FetchHttpClient().put(URL, { theme: "dark" });

    expect(sentInit(fetchSpy).keepalive).toBeUndefined();
  });
});
