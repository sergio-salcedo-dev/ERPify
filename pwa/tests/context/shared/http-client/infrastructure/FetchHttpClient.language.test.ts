import { afterEach, beforeEach, describe, expect, it, vi, type MockInstance } from "vitest";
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
