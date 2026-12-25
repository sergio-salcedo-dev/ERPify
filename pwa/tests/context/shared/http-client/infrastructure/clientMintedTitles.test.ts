import { afterEach, describe, expect, it, vi } from "vitest";
import english from "../../../../../messages/en/errors.json";
import { FetchHttpClient } from "@/context/shared/http-client/infrastructure/FetchHttpClient";
import type { HttpError } from "@/context/shared/http-client/domain/HttpError";

// The title a minted problem carries is what "Copy JSON" gives; the catalogue's is what the screen shows. They are
// written in two places, so an English reader must not find them different.
describe("the titles this client mints", () => {
  afterEach(() => {
    vi.restoreAllMocks();
    vi.useRealTimers();
  });

  const titleOf = (request: Promise<unknown>): Promise<string> =>
    request.then(
      () => expect.unreachable(),
      (error: unknown) => (error as HttpError).problem.title,
    );

  it("are the English of the catalogue", async () => {
    vi.spyOn(console, "error").mockImplementation(() => {});
    const fetchSpy = vi.spyOn(globalThis, "fetch");
    const client = new FetchHttpClient();

    fetchSpy.mockRejectedValueOnce(new TypeError("offline"));
    expect(await titleOf(client.get("/x"))).toBe(english.noAnswer.networkTitle);

    fetchSpy.mockImplementationOnce(
      (_input, init) =>
        new Promise((_resolve, reject) => {
          init?.signal?.addEventListener("abort", () => reject(new DOMException("", "AbortError")));
        }),
    );
    expect(await titleOf(client.get("/x", undefined, { timeoutMs: 1 }))).toBe(
      english.noAnswer.timeoutTitle,
    );

    fetchSpy.mockResolvedValueOnce(new Response("{}", { status: 200 }));
    const guard = (value: unknown): value is string => typeof value === "string";
    expect(await titleOf(client.get("/x", guard))).toBe(english.unexpectedAnswer);
  });
});
