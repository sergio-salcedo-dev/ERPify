import { describe, expect, it } from "vitest";
import { sameOriginPaginationLink } from "@/context/shared/search/infrastructure/sameOriginPaginationLink";

describe("sameOriginPaginationLink", () => {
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
    ["an empty link", ""],
  ])("refuses %s", (_label, link) => {
    expect(() => sameOriginPaginationLink(link)).toThrow(/pagination link/);
  });
});
