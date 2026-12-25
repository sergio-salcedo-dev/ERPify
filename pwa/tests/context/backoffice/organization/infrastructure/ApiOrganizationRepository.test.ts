import { describe, expect, it, vi } from "vitest";
import { ApiOrganizationRepository } from "@/context/backoffice/organization/infrastructure/ApiOrganizationRepository";
import type { HttpClient } from "@/context/shared/http-client/domain/HttpClient";

const organization = {
  id: "0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a50",
  name: "ERPify",
  createdAt: "2026-01-01T00:00:00+00:00",
  updatedAt: "2026-01-02T00:00:00+00:00",
};

const member = {
  userId: "0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a66",
  email: "admin@erpify.test",
  status: "ACTIVE",
  roles: ["ADMIN"],
  joinedAt: "2026-01-03T00:00:00+00:00",
};

const NEXT = "/api/v1/organization/members?limit=25&sort=joinedAt&direction=ASC&after=opaque";

const membersEnvelope = {
  data: [member],
  pagination: { hasNext: true, hasPrev: false, count: null, links: { next: NEXT, prev: null } },
};

/**
 * Runs the adapter's own response guard against the canned body, as the real client does: a stub that
 * returned the body unchecked would let a malformed response through and prove nothing about the guard.
 */
function httpClientReturning(response: unknown): HttpClient {
  return {
    get: vi.fn().mockImplementation((_url: string, validate?: (value: unknown) => boolean) => {
      if (validate && !validate(response)) {
        return Promise.reject(new Error("malformed-response-envelope"));
      }
      return Promise.resolve(response);
    }),
    post: vi.fn(),
    put: vi.fn(),
    patch: vi.fn(),
    putRaw: vi.fn(),
    delete: vi.fn(),
  };
}

function requestedUrl(httpClient: HttpClient): string {
  return String(vi.mocked(httpClient.get).mock.calls[0][0]);
}

describe("ApiOrganizationRepository.profile", () => {
  it("reads the caller's organization from the id-less route", async () => {
    const httpClient = httpClientReturning({ data: organization });

    const profile = await new ApiOrganizationRepository(httpClient).profile();

    expect(requestedUrl(httpClient)).toBe("/api/v1/organization");
    expect(profile).toEqual(organization);
  });

  it.each([
    ["no data member", {}],
    ["a name that is not a string", { data: { ...organization, name: 7 } }],
    ["a missing timestamp", { data: { id: organization.id, name: organization.name } }],
  ])("rejects a body with %s", async (_label, body) => {
    const httpClient = httpClientReturning(body);

    await expect(new ApiOrganizationRepository(httpClient).profile()).rejects.toThrow();
  });
});

describe("ApiOrganizationRepository.members", () => {
  it("asks for the first page oldest membership first, with no filter and no cursor", async () => {
    const httpClient = httpClientReturning(membersEnvelope);

    const page = await new ApiOrganizationRepository(httpClient).members(50);

    expect(requestedUrl(httpClient)).toBe(
      "/api/v1/organization/members?sort=joinedAt&direction=ASC&limit=50",
    );
    expect(page.items).toEqual([member]);
    expect(page.hasNext).toBe(true);
    expect(page.links.next).toBe(NEXT);
  });

  it("keeps a page shorter than its limit, and its next link, as the server sent them", async () => {
    const httpClient = httpClientReturning({ ...membersEnvelope, data: [] });

    const page = await new ApiOrganizationRepository(httpClient).members(25);

    expect(page.items).toEqual([]);
    expect(page.hasNext).toBe(true);
    expect(page.links.next).toBe(NEXT);
  });

  it("clamps the page size to the wire ceiling", async () => {
    const httpClient = httpClientReturning(membersEnvelope);

    await new ApiOrganizationRepository(httpClient).members(5000);

    expect(requestedUrl(httpClient)).toContain("limit=100");
  });

  it.each([
    ["a row without a user id", { ...membersEnvelope, data: [{ ...member, userId: undefined }] }],
    ["roles that are not strings", { ...membersEnvelope, data: [{ ...member, roles: [1] }] }],
    ["no pagination envelope", { data: [member] }],
    [
      "a page-numbered envelope",
      { data: [member], pagination: { currentPage: 1, hasMorePages: false } },
    ],
  ])("rejects a body with %s", async (_label, body) => {
    const httpClient = httpClientReturning(body);

    await expect(new ApiOrganizationRepository(httpClient).members(25)).rejects.toThrow();
  });
});

describe("ApiOrganizationRepository.followMembers", () => {
  it("fetches a server-issued link verbatim", async () => {
    const httpClient = httpClientReturning(membersEnvelope);

    await new ApiOrganizationRepository(httpClient).followMembers(NEXT);

    expect(requestedUrl(httpClient)).toBe(NEXT);
  });

  it("refuses a link that leaves the origin and sends nothing", async () => {
    const httpClient = httpClientReturning(membersEnvelope);
    const repository = new ApiOrganizationRepository(httpClient);

    await expect(
      repository.followMembers("https://evil.example/api/v1/organization/members"),
    ).rejects.toThrow(/pagination link/);
    expect(httpClient.get).not.toHaveBeenCalled();
  });
});
