import { afterEach, beforeEach, describe, expect, it, vi, type MockInstance } from "vitest";
import { HttpError } from "@/context/shared/http-client/domain/HttpError";
import { problemLanguage } from "@/context/shared/error/domain/problemLanguage";
import { FetchHttpClient } from "@/context/shared/http-client/infrastructure/FetchHttpClient";

const URL = "/api/v1/backoffice/banks";

describe("the language FetchHttpClient asks for", () => {
  let fetchSpy: MockInstance;
  const asked = (): string | null =>
    new Headers((fetchSpy.mock.calls.at(-1)?.[1] as RequestInit).headers).get("Accept-Language");

  beforeEach(() => {
    fetchSpy = vi
      .spyOn(globalThis, "fetch")
      .mockImplementation(() => Promise.resolve(new Response("{}", { status: 200 })));
  });

  afterEach(() => {
    fetchSpy.mockRestore();
    vi.unstubAllGlobals();
    document.documentElement.removeAttribute("lang");
  });

  it("is the page's on every verb, over one a caller names", async () => {
    document.documentElement.lang = "es";
    const client = new FetchHttpClient();
    const options = { headers: { "Accept-Language": "de", "X-CSRF-Token": "t" } };

    await client.get(URL, undefined, options);
    expect(asked()).toBe("es");
    await client.post(URL, {}, undefined, options);
    expect(asked()).toBe("es");
    await client.put(URL, {}, undefined, options);
    expect(asked()).toBe("es");
    await client.patch(URL, {}, undefined, options);
    expect(asked()).toBe("es");
    await client.putRaw(URL, new Blob(["x"]), undefined, options);
    expect(asked()).toBe("es");
    await client.delete(URL, options);
    expect(asked()).toBe("es");

    const sent = new Headers((fetchSpy.mock.calls[1][1] as RequestInit).headers);
    expect(sent.get("X-CSRF-Token")).toBe("t");
    expect(sent.get("Content-Type")).toBe("application/json");
  });

  it("follows a switch made between two requests", async () => {
    const client = new FetchHttpClient();
    document.documentElement.lang = "es";
    await client.get(URL);
    document.documentElement.lang = "en";
    await client.get(URL);

    expect(asked()).toBe("en");
  });

  it("is left to the browser when the page declares none this application speaks", async () => {
    document.documentElement.lang = "de";
    await new FetchHttpClient().get(URL);

    expect(asked()).toBeNull();
  });
});

describe("the language of an answer", () => {
  const received = {
    type: "bank-not-found",
    title: "No se ha encontrado el banco.",
    status: 404,
    instance: "i",
    "correlation-id": "c",
  };

  afterEach(() => {
    vi.restoreAllMocks();
    document.documentElement.removeAttribute("lang");
  });

  async function refusedWith(headers: HeadersInit, body: unknown = received): Promise<HttpError> {
    vi.spyOn(globalThis, "fetch").mockResolvedValue(
      new Response(JSON.stringify(body), { status: 404, headers }),
    );
    return new FetchHttpClient().get(URL).then(
      () => expect.unreachable(),
      (error: unknown) => error as HttpError,
    );
  }

  it("is the one the API states, whatever the page is in", async () => {
    document.documentElement.lang = "es";

    const spanish = await refusedWith({ "Content-Language": "es" });
    const english = await refusedWith({ "Content-Language": "en" });

    expect(problemLanguage(spanish.problem)).toBe("es");
    expect(problemLanguage(english.problem)).toBe("en");
  });

  it("is English when the API states none, or one this application does not speak", async () => {
    document.documentElement.lang = "es";

    expect(problemLanguage((await refusedWith({})).problem)).toBe("en");
    expect(problemLanguage((await refusedWith({ "Content-Language": "de" })).problem)).toBe("en");
    expect(problemLanguage((await refusedWith({ "Content-Language": "es, en" })).problem)).toBe(
      "en",
    );
  });

  it("stays the one it was asked for when the page switches while it is in flight", async () => {
    document.documentElement.lang = "es";
    vi.spyOn(globalThis, "fetch").mockImplementation(() => {
      document.documentElement.lang = "en";
      return Promise.resolve(
        new Response(JSON.stringify(received), {
          status: 404,
          headers: { "Content-Language": "es" },
        }),
      );
    });

    const error = await new FetchHttpClient()
      .get(URL)
      .catch((cause: unknown) => cause as HttpError);

    expect(problemLanguage((error as HttpError).problem)).toBe("es");
  });

  it("is English for a body that is no problem, which this client words itself", async () => {
    const error = await refusedWith({ "Content-Language": "es" }, { nothing: true });

    expect(error.problem.title).toBe("HTTP 404");
    expect(problemLanguage(error.problem)).toBe("en");
  });

  it("is no member of the problem, so what is copied is what was received", async () => {
    const error = await refusedWith({ "Content-Language": "es" });

    expect(JSON.parse(JSON.stringify(error.problem))).toEqual(received);
    expect(Object.keys(error.problem)).toEqual(Object.keys(received));
  });

  it("is lost by a copy, which holds whatever sentence the copier wrote", async () => {
    const { problem } = await refusedWith({ "Content-Language": "es" });

    expect(problemLanguage({ ...problem, title: "Written by a surface." })).toBe("en");
  });
});
