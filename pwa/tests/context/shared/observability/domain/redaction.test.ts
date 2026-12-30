import { describe, expect, it } from "vitest";
import {
  CURSOR_KEYS,
  IDENTITY_AXES,
  REDACTION_DENYLIST,
  isDenylistedKey,
  isIdentityAxisKey,
  scrubDeep,
} from "@/context/shared/observability/domain/redaction";

describe("redaction denylist", () => {
  it("mirrors the API key set", () => {
    expect([...REDACTION_DENYLIST]).toEqual([
      "password",
      "token",
      "secret",
      "authorization",
      "cookie",
      "ssn",
      "iban",
      "email",
      "phone_number",
      "address",
    ]);
  });

  it("matches keys case-insensitively (substring)", () => {
    expect(isDenylistedKey("Password")).toBe(true);
    expect(isDenylistedKey("AUTHORIZATION")).toBe(true);
    expect(isDenylistedKey("token")).toBe(true);
    expect(isDenylistedKey("user_password")).toBe(true);
    expect(isDenylistedKey("name")).toBe(false);
  });
});

describe("identity axes", () => {
  // The API's RequestUriRedaction::IDENTITY_KEYS holds the same three, and no gate compares the two lists,
  // so this pins one side against an accidental edit — it cannot see drift introduced on the other.
  it("holds exactly the three identity axes", () => {
    expect([...IDENTITY_AXES]).toEqual(["actorid", "resourceid", "correlationid"]);
  });

  it("matches every axis case-insensitively", () => {
    expect(isIdentityAxisKey("actorId")).toBe(true);
    expect(isIdentityAxisKey("RESOURCEID")).toBe(true);
    expect(isIdentityAxisKey("correlationId")).toBe(true);
  });

  // The wire spells the index and the array suffix differently depending on whether the caller used
  // http_build_query, axios or jQuery, and all of them name the same axis to the server. These are the
  // decoded forms: the predicate is handed keys URLSearchParams has already decoded once, so a
  // percent-encoded spelling is the caller's decoding, not this function's, to answer for.
  it("matches the value axis of the positional search grammar at any index and array suffix", () => {
    expect(isIdentityAxisKey("filters[0][value]")).toBe(true);
    expect(isIdentityAxisKey("filters[][value]")).toBe(true);
    expect(isIdentityAxisKey("filters[12][value][2]")).toBe(true);
    expect(isIdentityAxisKey("filters[-1][value][]")).toBe(true);
  });

  // Unlike the denylist above, an axis is matched whole: these keys are payload properties the UI needs,
  // and folding them in would start stripping fields rather than redacting identifiers.
  it("does not match a key that merely contains an axis", () => {
    expect(isIdentityAxisKey("actorIdList")).toBe(false);
    expect(isIdentityAxisKey("xcorrelationid")).toBe(false);
  });

  // A cursor is sealed by the API, so this hides an opaque token; it is what keeps a format that stopped
  // being opaque out of the event.
  it("matches the two keyset cursor parameters whole, in any casing", () => {
    expect([...CURSOR_KEYS]).toEqual(["after", "before"]);
    expect(isIdentityAxisKey("after")).toBe(true);
    expect(isIdentityAxisKey("Before")).toBe(true);
    expect(isIdentityAxisKey("after[]")).toBe(true);
    expect(isIdentityAxisKey("before[0]")).toBe(true);
    expect(isIdentityAxisKey("after[a][b]")).toBe(true);
    expect(isIdentityAxisKey("afterwards[]")).toBe(false);
    expect(isIdentityAxisKey("createdAfter")).toBe(false);
    expect(isIdentityAxisKey("beforeTax")).toBe(false);
    expect(isIdentityAxisKey("after[a]b")).toBe(false);
    expect(isIdentityAxisKey("after[")).toBe(false);
    expect(isIdentityAxisKey("[]after")).toBe(false);
    expect(isIdentityAxisKey("after[[a]")).toBe(true);
  });

  it("reads a key of brackets in linear time", () => {
    const elapsed = (key: string): number => {
      const start = performance.now();
      expect(isIdentityAxisKey(key)).toBe(false);
      return performance.now() - start;
    };

    // Quadratic, either key takes seconds.
    expect(elapsed("[".repeat(200_000))).toBeLessThan(500);
    expect(elapsed(`${"[]".repeat(100_000)}x`)).toBeLessThan(500);
    expect(elapsed(`after${"[".repeat(200_000)}`)).toBeLessThan(500);
  });

  it("leaves the non-identity axes of the same grammar alone", () => {
    expect(isIdentityAxisKey("filters[0][field]")).toBe(false);
    expect(isIdentityAxisKey("filters[0][operator]")).toBe(false);
    expect(isIdentityAxisKey("limit")).toBe(false);
  });

  // An axis is matched whole, so one byte of padding was enough to miss it. The request 4xxs, and a 4xx is
  // what the API's fingers_crossed buffer flushes on the next 5xx — the value reaches a sink either way.
  it("matches an axis padded with a control byte or whitespace", () => {
    expect(isIdentityAxisKey("actorId\u0000")).toBe(true);
    expect(isIdentityAxisKey("actorId\n")).toBe(true);
    expect(isIdentityAxisKey("actorId\t")).toBe(true);
    expect(isIdentityAxisKey("actorId\u007F")).toBe(true);
    expect(isIdentityAxisKey("actor Id")).toBe(true);
    expect(isIdentityAxisKey("filters[0][value] ")).toBe(true);
  });

  // URLSearchParams decodes exactly once, which is a level short of the API's MAX_DECODE_PASSES. A caller
  // who double-encodes hands this a key still spelling `filters%5B0%5D%5Bvalue%5D`.
  it("matches a key still encoded after the caller's single decoding", () => {
    expect(isIdentityAxisKey("filters%5B0%5D%5Bvalue%5D")).toBe(true);
    expect(isIdentityAxisKey("actor%49d")).toBe(true);
  });

  // decodeURIComponent throws on a malformed escape. A redactor that throws inside a telemetry hook takes
  // the whole event with it, so the reduction stops at what it has rather than propagating.
  it("survives a malformed escape instead of throwing at the sink", () => {
    expect(() => isIdentityAxisKey("%")).not.toThrow();
    expect(() => isIdentityAxisKey("%zz")).not.toThrow();
    expect(() => isIdentityAxisKey("actorId%")).not.toThrow();
    expect(isIdentityAxisKey("filters%5B0%5D%5Bvalue%5D%")).toBe(false);
  });
});

describe("scrubDeep", () => {
  it("strips denylisted keys at the top level, keeping the rest", () => {
    expect(scrubDeep({ name: "Acme", token: "abc", id: 1 })).toEqual({ name: "Acme", id: 1 });
  });

  it("strips recursively at every depth, including inside arrays", () => {
    const input = {
      user: { name: "x", password: "p", profile: { secret: "s", age: 3 } },
      items: [{ iban: "ES00", label: "ok" }],
    };
    expect(scrubDeep(input)).toEqual({
      user: { name: "x", profile: { age: 3 } },
      items: [{ label: "ok" }],
    });
  });

  it("passes primitives and null through untouched", () => {
    expect(scrubDeep("hello")).toBe("hello");
    expect(scrubDeep(42)).toBe(42);
    expect(scrubDeep(null)).toBeNull();
    expect(scrubDeep(undefined)).toBeUndefined();
  });

  it("is bounded against cyclic structures (does not throw / loop)", () => {
    const cyclic: Record<string, unknown> = { name: "x" };
    cyclic.self = cyclic;
    expect(() => scrubDeep(cyclic)).not.toThrow();
  });

  it("returns a sentinel at the depth cap so a deeply-nested secret never rides out raw", () => {
    // 10 levels deep — past MAX_DEPTH (8). The object at the cap is replaced by a
    // sentinel string, so a `password` below the cap cannot be emitted verbatim.
    let deep: Record<string, unknown> = { password: "leak", level: 99 };
    for (let i = 0; i < 10; i += 1) {
      deep = { nested: deep };
    }
    const serialized = JSON.stringify(scrubDeep(deep));
    expect(serialized).toContain("[depth-limited]");
    expect(serialized).not.toContain("leak");
  });

  it("returns a sentinel when the node budget (1000) is exceeded", () => {
    const wide: Record<string, unknown> = {};
    for (let i = 0; i < 1001; i += 1) {
      wide[`k${i}`] = { psw: "p" }; // use a non-denylisted key so it doesn't just skip it immediately without traversing
    }
    const scrubbed = scrubDeep(wide) as Record<string, unknown>;
    // Some keys will be scrubbed, but eventually it hits the node cap.
    expect(JSON.stringify(scrubbed)).toContain("[node-limited]");
  });

  it("passes through Dates, Maps, and Sets untouched instead of destroying them", () => {
    const now = new Date();
    const map = new Map([["a", 1]]);
    const set = new Set([1]);
    const input = { now, map, set };

    const scrubbed = scrubDeep(input) as typeof input;
    expect(scrubbed.now).toBe(now);
    expect(scrubbed.map).toBe(map);
    expect(scrubbed.set).toBe(set);
  });

  it("passes through custom class instances untouched", () => {
    class User {
      constructor(public name: string) {}
    }
    const user = new User("Alice");
    expect(scrubDeep(user)).toBe(user);
  });

  it("scrubs objects with no prototype (Object.create(null))", () => {
    const noProto = Object.create(null);
    noProto.token = "secret";
    noProto.ok = true;
    expect(scrubDeep(noProto)).toEqual({ ok: true });
  });
});
