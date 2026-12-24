import { describe, expect, it } from "vitest";
import { sameOriginPaginationLink } from "@/context/shared/search/infrastructure/sameOriginPaginationLink";

describe("sameOriginPaginationLink", () => {
  it("trims surrounding whitespace and accepts any same-origin absolute path", () => {
    expect(sameOriginPaginationLink("  /api/v1/anything?after=c \n")).toBe(
      "/api/v1/anything?after=c",
    );
  });

  it("returns a path-absolute relative link unchanged", () => {
    const link = "/api/v1/organization/members?limit=25&sort=email&after=opaque-cursor";

    expect(sameOriginPaginationLink(link)).toBe(link);
  });

  it.each([
    ["an absolute URL on another host", "https://evil.example/api/v1/organization/members?after=c"],
    ["a protocol-relative URL", "//evil.example/api/v1/organization/members"],
    ["a path that is not absolute", "api/v1/organization/members?after=c"],
    ["a script-bearing scheme", "javascript:alert(1)"],
    ["a backslash-smuggled host", "/\\evil.example/api"],
    ["an upper-case scheme", "HTTPS://evil.example/api/v1/organization/members"],
    ["an upper-case script scheme", "JAVASCRIPT:alert(1)"],
    ["a tab hiding a second slash", "/\t/evil.example/api"],
    ["a newline hiding a second slash", "/\n/evil.example/api"],
    ["an empty link", ""],
  ])("refuses %s", (_label, link) => {
    expect(() => sameOriginPaginationLink(link)).toThrow(/pagination link/);
  });
});
