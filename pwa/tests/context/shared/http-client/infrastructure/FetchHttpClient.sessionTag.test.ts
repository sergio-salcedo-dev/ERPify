import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";

const HERE = "/backoffice/banks";
const STALE = {
  type: "active-membership-changed",
  title: "This page belongs to an earlier session. Reload it and try again.",
  status: 409,
  instance: "0190ffff-aaaa-7bbb-8ccc-0d1e2f3a4b5c",
  "correlation-id": "0190ffff-aaaa-7bbb-8ccc-0d1e2f3a4b5d",
};

describe("FetchHttpClient and the session a page was drawn for", () => {
  const fetchMock = vi.fn<typeof fetch>();
  const replace = vi.fn();

  beforeEach(() => {
    vi.resetModules();
    fetchMock.mockReset().mockImplementation(async () => Response.json({ data: [] }));
    replace.mockReset();
    vi.stubGlobal("fetch", fetchMock);
    vi.stubGlobal("location", { pathname: "/backoffice/banks", search: "?page=2", replace });
  });

  afterEach(() => vi.unstubAllGlobals());

  async function fresh() {
    const { FetchHttpClient } =
      await import("@/context/shared/http-client/infrastructure/FetchHttpClient");
    const tag = await import("@/context/shared/http-client/infrastructure/sessionTag");
    return { client: new FetchHttpClient(), ...tag };
  }

  function sentTag(call: number): string | null {
    return new Headers(fetchMock.mock.calls[call][1]?.headers).get("X-Session-Tag");
  }

  it("sends no tag before the server gave one, and then sends it on every verb", async () => {
    const { client, rememberSessionTag } = await fresh();

    await client.get("/api/v1/me");
    rememberSessionTag("0123456789abcdef");
    await client.get("/api/v1/x");
    await client.post("/api/v1/x", {});
    await client.put("/api/v1/x", {});
    await client.patch("/api/v1/x", {});
    await client.putRaw("/api/v1/x", new Blob(["x"]));
    await client.delete("/api/v1/x");
    await client.download("/api/v1/x").catch(() => undefined);

    expect(sentTag(0)).toBeNull();
    expect(fetchMock.mock.calls.slice(1).map((_, call) => sentTag(call + 1))).toEqual(
      Array.from({ length: 7 }, () => "0123456789abcdef"),
    );
  });

  it("sends the tag of an upload that reports its progress", async () => {
    const { client, rememberSessionTag } = await fresh();
    const headers = new Map<string, string>();
    class RecordingXhr {
      upload = {};
      status = 200;
      responseText = "{}";
      onload: () => void = () => undefined;
      open = vi.fn();
      setRequestHeader = (name: string, value: string) => headers.set(name.toLowerCase(), value);
      getAllResponseHeaders = () => "";
      send = () => this.onload();
    }
    vi.stubGlobal("XMLHttpRequest", RecordingXhr);
    rememberSessionTag("0123456789abcdef");

    await client.putRaw("/api/v1/x", new Blob(["x"]), undefined, { onUploadProgress: vi.fn() });

    expect(headers.get("x-session-tag")).toBe("0123456789abcdef");
  });

  it("goes on with the tag of the session an answer opened for this page", async () => {
    const { client, rememberSessionTag, currentSessionTag } = await fresh();
    rememberSessionTag("0123456789abcdef");
    fetchMock.mockResolvedValueOnce(
      new Response(null, { status: 204, headers: { "X-Session-Tag": "fedcba9876543210" } }),
    );

    await client.post("/api/v1/me/password", {});
    expect(currentSessionTag()).toBe("fedcba9876543210");

    await client.get("/api/v1/x");
    expect(currentSessionTag()).toBe("fedcba9876543210");
  });

  // The page of a link holds its token and nothing else does, so a reload would leave "invalid link" behind. It was
  // opened while somebody else was signed in, and what it is answered opens a session of its own.
  it.each(["/accept", "/reset-password", "/recovery/redeem", "/login"])(
    "keeps the page that asked for %s, and goes on as whoever it signed in",
    async (path) => {
      const { client, rememberSessionTag } = await fresh();
      rememberSessionTag("0123456789abcdef");
      fetchMock.mockResolvedValueOnce(
        new Response(null, { status: 204, headers: { "X-Session-Tag": "fedcba9876543210" } }),
      );
      // The server refuses a request that carries another tag than the one it announced last.
      fetchMock.mockImplementation(async (_input, init) =>
        new Headers(init?.headers).get("X-Session-Tag") === "fedcba9876543210"
          ? Response.json({ data: {} })
          : Response.json(STALE, { status: 409 }),
      );

      await client.post(`/api/v1/backoffice${path}`, {});
      await expect(client.get("/api/v1/me")).resolves.toEqual({ data: {} });

      expect(replace).not.toHaveBeenCalled();
    },
  );

  // Their token is nowhere but in the page, and the language can be changed on each of them.
  it.each([
    ["/accept-invitation", 409],
    ["/reset-password", 409],
    ["/recovery", 409],
    ["/login", 409],
    ["/accept-invitation", 401],
    ["/reset-password", 401],
    ["/recovery", 401],
  ])(
    "keeps %s when saving the language is refused with %i, and asks who is there",
    async (page, status) => {
      vi.stubGlobal("location", { pathname: page, search: "", replace });
      const { client, rememberSessionTag, currentSessionTag, onSessionLeftBehind } = await fresh();
      const { ApiUserPreferencesRepository } =
        await import("@/context/shared/preferences/infrastructure/ApiUserPreferencesRepository");
      const ask = vi.fn();
      onSessionLeftBehind(ask);
      rememberSessionTag("0123456789abcdef");
      const answer = status === 409 ? STALE : { ...STALE, type: "unauthenticated", status };
      fetchMock.mockResolvedValueOnce(Response.json(answer, { status }));

      await expect(
        new ApiUserPreferencesRepository(client).save({ language: "es" }),
      ).rejects.toBeDefined();

      expect(replace).not.toHaveBeenCalled();
      expect(ask).toHaveBeenCalledTimes(1);
      expect(currentSessionTag()).toBeNull();
    },
  );

  it.each(["get", "delete", "download"] as const)(
    "loads the page again, once, when a %s is refused as stale",
    async (verb) => {
      const { client, rememberSessionTag } = await fresh();
      rememberSessionTag("0123456789abcdef");
      fetchMock.mockImplementation(async () => Response.json(STALE, { status: 409 }));

      await expect(client[verb]("/api/v1/x")).rejects.toMatchObject({
        problem: { type: "active-membership-changed" },
      });
      await expect(client[verb]("/api/v1/x")).rejects.toBeDefined();

      expect(replace.mock.calls).toEqual([[HERE]]);
    },
  );

  it("waits for whoever is showing a credential once, and then loads the page again", async () => {
    const { client } = await fresh();
    const { holdCredentialReplacementReload } =
      await import("@/context/shared/navigation/infrastructure/credentialReplacement");
    const release = holdCredentialReplacementReload();
    fetchMock.mockImplementation(async () => Response.json(STALE, { status: 409 }));

    await client.get("/api/v1/x").catch(() => undefined);
    expect(replace).not.toHaveBeenCalled();

    release();
    expect(replace.mock.calls).toEqual([[HERE]]);
  });

  it.each([
    ["another conflict", Response.json({ ...STALE, type: "name-taken" }, { status: 409 })],
    ["a conflict that is no problem document", new Response("busy", { status: 409 })],
    [
      "the same type under another status",
      Response.json({ ...STALE, status: 400 }, { status: 400 }),
    ],
  ])("stays on the page for %s", async (_name, answer) => {
    const { client } = await fresh();
    fetchMock.mockResolvedValueOnce(answer);

    await expect(client.get("/api/v1/x")).rejects.toBeDefined();

    expect(replace).not.toHaveBeenCalled();
  });

  it("does not take the document from a sign-out already leaving", async () => {
    const { client } = await fresh();
    const { claimDeparture, DepartureReason } =
      await import("@/context/shared/navigation/application/departure");
    claimDeparture(DepartureReason.SIGN_OUT);
    fetchMock.mockImplementation(async () => Response.json(STALE, { status: 409 }));

    await client.get("/api/v1/x").catch(() => undefined);

    expect(replace).not.toHaveBeenCalled();
  });

  it("remembers nothing where there is no document", async () => {
    const { rememberSessionTag, currentSessionTag } = await fresh();
    vi.stubGlobal("window", undefined);

    rememberSessionTag("0123456789abcdef");

    expect(currentSessionTag()).toBeNull();
  });
});
