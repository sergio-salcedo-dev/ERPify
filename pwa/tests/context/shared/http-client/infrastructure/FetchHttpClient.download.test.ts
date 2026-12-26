import { afterEach, beforeEach, describe, expect, it, vi, type MockInstance } from "vitest";
import {
  MALFORMED_RESPONSE_ENVELOPE,
  NETWORK_ERROR,
  REQUEST_TIMEOUT,
} from "@/context/shared/http-client/domain/HttpClient";
import { HttpError } from "@/context/shared/http-client/domain/HttpError";
import { FetchHttpClient } from "@/context/shared/http-client/infrastructure/FetchHttpClient";

const URL = "/api/v1/backoffice/audit/timeline/export";
const BYTES = "\uFEFFid,level\r\n1,security\r\n";
const SIZE = String(new TextEncoder().encode(BYTES).length);

describe("FetchHttpClient.download", () => {
  let fetchSpy: MockInstance<typeof fetch>;

  beforeEach(() => {
    fetchSpy = vi.spyOn(globalThis, "fetch");
  });

  afterEach(() => {
    vi.useRealTimers();
    fetchSpy.mockRestore();
  });

  async function failureOf(download: Promise<unknown>): Promise<HttpError> {
    const failure = await download.then(
      () => null,
      (error: unknown) => error,
    );
    if (!(failure instanceof HttpError))
      throw new Error("the download did not fail as an HttpError");
    return failure;
  }

  function answers(headers: HeadersInit, body: BodyInit = BYTES, status = 200): void {
    fetchSpy.mockResolvedValue(new Response(body, { status, headers }));
  }

  it("hands over the bytes as they arrived and the name the server gave them", async () => {
    answers({ "Content-Length": SIZE, "Content-Disposition": 'attachment; filename="a.csv"' });

    const file = await new FetchHttpClient().download(URL);

    expect(Array.from(new Uint8Array(await file.content.arrayBuffer()))).toEqual(
      Array.from(new TextEncoder().encode(BYTES)),
    );
    expect(file.contentDisposition).toBe('attachment; filename="a.csv"');
  });

  it.each([
    ["shorter than it was declared", { "Content-Length": "4096" }],
    ["of no declared size", {}],
  ])("refuses a body %s, because it may be cut short", async (_case, headers) => {
    answers(headers);

    const failure = await failureOf(new FetchHttpClient().download(URL));

    expect(failure.problem.type).toBe(MALFORMED_RESPONSE_ENVELOPE);
  });

  it("reports the server's refusal as the problem it is", async () => {
    const problem = {
      type: "audit-export-too-large",
      title: "Too many entries to export.",
      status: 422,
      instance: "i",
      "correlation-id": "c",
    };
    answers({ "Content-Type": "application/problem+json" }, JSON.stringify(problem), 422);

    expect((await failureOf(new FetchHttpClient().download(URL))).problem).toMatchObject(problem);
  });

  it("reports a transfer that breaks as no answer", async () => {
    fetchSpy.mockRejectedValue(new TypeError("Failed to fetch"));

    expect((await failureOf(new FetchHttpClient().download(URL))).problem.type).toBe(NETWORK_ERROR);
  });

  it("gives up on a body that stalls past the caller's own budget", async () => {
    vi.useFakeTimers();
    fetchSpy.mockImplementation((_input, init) => {
      const stalled = new ReadableStream({
        start(controller) {
          init?.signal?.addEventListener("abort", () =>
            controller.error(new DOMException("aborted", "AbortError")),
          );
        },
      });
      return Promise.resolve(new Response(stalled, { headers: { "Content-Length": SIZE } }));
    });

    const failure = failureOf(new FetchHttpClient().download(URL, { timeoutMs: 50 }));
    await vi.advanceTimersByTimeAsync(60);

    expect((await failure).problem.type).toBe(REQUEST_TIMEOUT);
  });

  it("drops the request its caller gives up, without reporting a problem", async () => {
    fetchSpy.mockImplementation(
      (_input, init) =>
        new Promise((_resolve, reject) => {
          init?.signal?.addEventListener("abort", () => reject(init.signal?.reason));
        }),
    );
    const caller = new AbortController();
    const outcome = new FetchHttpClient().download(URL, { signal: caller.signal }).then(
      () => null,
      (error: unknown) => error,
    );

    caller.abort();

    expect(await outcome).toHaveProperty("name", "AbortError");
  });
});
