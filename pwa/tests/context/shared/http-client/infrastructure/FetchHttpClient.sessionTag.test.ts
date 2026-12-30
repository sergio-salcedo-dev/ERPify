import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";

const HERE = "/backoffice/banks";
const MARK = "erpify:credential-replaced";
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

  afterEach(() => {
    vi.unstubAllGlobals();
    localStorage.clear();
  });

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

  it("keeps where to go on afterwards while the organization is being chosen", async () => {
    const search = "?next=%2Fbackoffice%2Fbanks";
    vi.stubGlobal("location", { pathname: "/choose-organization", search, replace });
    const { client } = await fresh();
    fetchMock.mockImplementation(async () => Response.json(STALE, { status: 409 }));

    await expect(client.get("/api/v1/me")).rejects.toBeDefined();

    expect(replace.mock.calls).toEqual([[`/choose-organization${search}`]]);
  });

  describe("on a page that holds something unsaved", () => {
    async function withUnsavedWork() {
      const opened = await fresh();
      const { registerUnsavedWork } =
        await import("@/context/shared/navigation/application/unsavedWork");
      const { isMoveHeld } = await import("@/context/shared/navigation/application/heldMove");
      const { loadForMovedSession } =
        await import("@/context/shared/navigation/infrastructure/movedSession");
      return { ...opened, saved: registerUnsavedWork(() => true), isMoveHeld, loadForMovedSession };
    }

    it("leaves no request able to take the page away, and lets the person do it", async () => {
      const { client, isMoveHeld, loadForMovedSession } = await withUnsavedWork();
      fetchMock.mockImplementation(async () => Response.json(STALE, { status: 409 }));

      await expect(client.post("/api/v1/x", {})).rejects.toMatchObject({
        problem: { type: "active-membership-changed" },
      });
      await expect(client.get("/api/v1/x")).rejects.toBeDefined();
      fetchMock.mockImplementation(async () => new Response(null, { status: 401 }));
      await expect(client.get("/api/v1/x")).rejects.toBeDefined();

      expect(replace).not.toHaveBeenCalled();
      expect(isMoveHeld()).toBe(true);

      loadForMovedSession();
      expect(replace.mock.calls).toEqual([[HERE]]);
    });

    it("is not taken away by a request sent under the replaced cookie either", async () => {
      const { client, isMoveHeld } = await withUnsavedWork();
      localStorage.setItem(MARK, String(Date.now()));
      fetchMock.mockImplementation(async () => new Response(null, { status: 401 }));

      await Promise.allSettled([client.get("/api/v1/x"), client.get("/api/v1/y")]);

      expect(replace).not.toHaveBeenCalled();
      expect(isMoveHeld()).toBe(true);
    });

    it("stays when the session just ends, and is given to nobody who signs in after", async () => {
      const { client, rememberSessionTag, isMoveHeld, saved } = await withUnsavedWork();
      rememberSessionTag("0123456789abcdef");
      fetchMock.mockImplementation(async () => new Response(null, { status: 401 }));

      await expect(client.post("/api/v1/x", {})).rejects.toMatchObject({
        problem: { status: 401 },
      });

      expect(replace).not.toHaveBeenCalled();
      expect(isMoveHeld()).toBe(true);

      // Somebody else signs in: the server refuses this page by its tag, and the page neither leaves nor changes it.
      fetchMock.mockImplementation(async () => Response.json(STALE, { status: 409 }));
      await expect(client.post("/api/v1/x", {})).rejects.toBeDefined();
      await expect(client.post("/api/v1/x", {})).rejects.toBeDefined();
      expect(replace).not.toHaveBeenCalled();
      expect(fetchMock.mock.calls.map((_, call) => sentTag(call))).toEqual(
        Array.from({ length: 3 }, () => "0123456789abcdef"),
      );

      fetchMock.mockImplementation(async () => new Response(null, { status: 401 }));
      saved();
      await client.get("/api/v1/x").catch(() => undefined);
      expect(replace.mock.calls).toEqual([
        [`/login?next=${encodeURIComponent(HERE)}&reason=session-expired`],
      ]);
    });

    it.each([
      ["401", () => new Response(null, { status: 401 })],
      ["409", () => Response.json(STALE, { status: 409 })],
    ])("says nothing of a %s that its own change of session explains", async (_status, answer) => {
      const { client, rememberSessionTag, isMoveHeld } = await withUnsavedWork();
      const { holdCredentialReplacementReload, markCredentialReplaced } =
        await import("@/context/shared/navigation/infrastructure/credentialReplacement");
      rememberSessionTag("0123456789abcdef");
      const release = holdCredentialReplacementReload();
      fetchMock.mockImplementation(async () => answer());
      await client.get("/api/v1/x").catch(() => undefined);

      rememberSessionTag("fedcba9876543210");
      markCredentialReplaced();
      release();

      expect(isMoveHeld()).toBe(false);
      expect(replace).not.toHaveBeenCalled();
    });

    it("does not hold a sign-out that is already leaving", async () => {
      const { client, isMoveHeld } = await withUnsavedWork();
      const { claimDeparture, currentDeparture, DepartureReason } =
        await import("@/context/shared/navigation/application/departure");
      claimDeparture(DepartureReason.SIGN_OUT);
      fetchMock.mockImplementation(async () => new Response(null, { status: 401 }));

      await client.get("/api/v1/x").catch(() => undefined);

      expect(isMoveHeld()).toBe(false);
      expect(currentDeparture()).toBe(DepartureReason.SIGN_OUT);
      expect(replace).not.toHaveBeenCalled();
    });

    it("loads again by itself once nothing is unsaved", async () => {
      const { client, saved } = await withUnsavedWork();
      fetchMock.mockImplementation(async () => Response.json(STALE, { status: 409 }));
      await client.get("/api/v1/x").catch(() => undefined);

      saved();
      await client.get("/api/v1/x").catch(() => undefined);

      expect(replace.mock.calls).toEqual([[HERE]]);
    });
  });

  it.each([
    ["with its filters, after a change of its own", "own", `${HERE}?page=2`],
    ["without them, after a change of another tab", "another", HERE],
  ])("comes back to the page %s, when the session ends much later", async (_how, whose, path) => {
    vi.useFakeTimers({ toFake: ["Date"], now: 1_000_000 });
    try {
      const { client } = await fresh();
      const { markCredentialReplaced, rememberCredentialReplacement } =
        await import("@/context/shared/navigation/infrastructure/credentialReplacement");
      rememberCredentialReplacement(null, true);
      if (whose === "own") markCredentialReplaced();
      else localStorage.setItem(MARK, String(Date.now()));
      vi.setSystemTime(1_000_000 + 10 * 60_000);
      fetchMock.mockImplementation(async () => new Response(null, { status: 401 }));

      await client.get("/api/v1/x").catch(() => undefined);

      expect(replace.mock.calls).toEqual([
        [`/login?next=${encodeURIComponent(path)}&reason=session-expired`],
      ]);
    } finally {
      vi.useRealTimers();
    }
  });

  it("says why somebody has to sign in when a change nobody confirmed took the session long ago", async () => {
    vi.useFakeTimers({ toFake: ["Date"], now: 1_000_000 });
    try {
      const { client } = await fresh();
      const { announceCredentialReplacement, rememberCredentialReplacement, ReplacementOutcome } =
        await import("@/context/shared/navigation/infrastructure/credentialReplacement");
      rememberCredentialReplacement(null, true);
      announceCredentialReplacement()(ReplacementOutcome.UNKNOWN);
      vi.setSystemTime(1_000_000 + 10 * 60_000);
      fetchMock.mockImplementation(async () => new Response(null, { status: 401 }));

      await client.get("/api/v1/x").catch(() => undefined);

      expect(replace.mock.calls).toEqual([
        [`/login?next=${encodeURIComponent(HERE)}&reason=access-unconfirmed`],
      ]);
    } finally {
      vi.useRealTimers();
    }
  });

  it("goes on in the session its own request opened, though the one before was known to be gone", async () => {
    const { client } = await fresh();
    const { isSessionGone, noteSessionGone } =
      await import("@/context/shared/navigation/application/heldMove");
    noteSessionGone();
    fetchMock.mockResolvedValueOnce(
      new Response(null, { status: 204, headers: { "X-Session-Tag": "fedcba9876543210" } }),
    );

    await client.post("/api/v1/x", {});

    expect(isSessionGone()).toBe(false);
  });

  it.each([
    ["a 401", () => new Response(null, { status: 401 }), true],
    ["a refusal as stale", () => Response.json(STALE, { status: 409 }), true],
    ["a 401 right after a change in another tab", () => new Response(null, { status: 401 }), false],
  ])(
    "knows after %s, on a page that shows a credential once, whether its session is gone",
    async (what, answer, gone) => {
      const { client } = await fresh();
      const { isMoveHeld, isSessionGone } =
        await import("@/context/shared/navigation/application/heldMove");
      const { holdCredentialReplacementReload } =
        await import("@/context/shared/navigation/infrastructure/credentialReplacement");
      holdCredentialReplacementReload();
      if (what.endsWith("another tab")) localStorage.setItem(MARK, String(Date.now()));
      fetchMock.mockImplementation(async () => answer());

      await client.get("/api/v1/x").catch(() => undefined);

      expect(isSessionGone()).toBe(gone);
      expect(isMoveHeld()).toBe(false);
      expect(replace).not.toHaveBeenCalled();
    },
  );

  describe("while another tab changes the organization", () => {
    const answer401 = async (): Promise<Response> => new Response(null, { status: 401 });

    it.each([
      ["before", (settle: () => void, answer: () => Promise<void>) => answer().then(settle)],
      ["after", async (settle: () => void, answer: () => Promise<void>) => (settle(), answer())],
    ])("takes a 401 read %s the outcome for the session before", async (_order, run) => {
      const { client } = await fresh();
      // The other tab: a module of its own over the same storage.
      vi.resetModules();
      const { announceCredentialReplacement, ReplacementOutcome } =
        await import("@/context/shared/navigation/infrastructure/credentialReplacement");
      const settle = announceCredentialReplacement();
      fetchMock.mockImplementation(answer401);

      await run(
        () => settle(ReplacementOutcome.DONE),
        () => client.get("/api/v1/x").then(undefined, () => undefined),
      );

      expect(replace.mock.calls).toEqual([[HERE]]);
    });

    it.each(["before", "after"])(
      "leaves the tab that asked where it is going when a 401 is read %s the outcome",
      async (order) => {
        const { client } = await fresh();
        const { claimDeparture, DepartureReason } =
          await import("@/context/shared/navigation/application/departure");
        const { announceCredentialReplacement, ReplacementOutcome } =
          await import("@/context/shared/navigation/infrastructure/credentialReplacement");
        claimDeparture(DepartureReason.ORGANIZATION_SWITCH);
        const settle = announceCredentialReplacement();
        if (order === "after") settle(ReplacementOutcome.DONE);
        fetchMock.mockImplementation(answer401);

        await client.get("/api/v1/x").catch(() => undefined);

        expect(replace).not.toHaveBeenCalled();
      },
    );

    it("takes a 401 for the end of the session once the change was refused", async () => {
      const { client } = await fresh();
      vi.resetModules();
      const { announceCredentialReplacement, ReplacementOutcome } =
        await import("@/context/shared/navigation/infrastructure/credentialReplacement");
      announceCredentialReplacement()(ReplacementOutcome.REFUSED);
      fetchMock.mockImplementation(answer401);

      await client.get("/api/v1/x").catch(() => undefined);

      expect(replace).toHaveBeenCalledWith(expect.stringContaining("reason=session-expired"));
    });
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

  it.each([
    ["401", () => new Response(null, { status: 401 })],
    ["409", () => Response.json(STALE, { status: 409 })],
  ])(
    "takes a %s to what it sent before its own change of session for nothing about the page",
    async (_status, late) => {
      const { client, rememberSessionTag } = await fresh();
      const { registerUnsavedWork } =
        await import("@/context/shared/navigation/application/unsavedWork");
      const { isMoveHeld } = await import("@/context/shared/navigation/application/heldMove");
      rememberSessionTag("0123456789abcdef");
      let answer!: (response: Response) => void;
      fetchMock.mockImplementationOnce(() => new Promise((resolve) => (answer = resolve)));
      const list = client.get("/api/v1/backoffice/banks");

      // What a password change does in the tab that asked for it.
      rememberSessionTag("fedcba9876543210");
      localStorage.setItem(MARK, String(Date.now()));
      const release = registerUnsavedWork(() => true);
      answer(late());
      await expect(list).rejects.toMatchObject({ problem: { status: Number(_status) } });
      expect(isMoveHeld()).toBe(false);
      release();

      fetchMock.mockImplementationOnce(() => new Promise((resolve) => (answer = resolve)));
      const current = client.get("/api/v1/backoffice/banks");
      expect(replace).not.toHaveBeenCalled();
      answer(late());
      await current.catch(() => undefined);
      expect(replace).toHaveBeenCalledTimes(1);
    },
  );
});
