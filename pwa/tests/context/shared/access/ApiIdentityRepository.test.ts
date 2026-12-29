import { describe, expect, it, vi } from "vitest";
import { ApiIdentityRepository } from "@/context/shared/access/infrastructure/ApiIdentityRepository";
import { PasswordChange } from "@/context/shared/access/domain/IdentityRepository";
import { HttpError } from "@/context/shared/http-client/domain/HttpError";
import { HttpStatus } from "@/context/shared/http-client/domain/HttpStatus";
import { API_ENDPOINTS } from "@/context/shared/http-client/infrastructure/ApiEndpoints";
import { UserStatus } from "@/context/shared/access/domain/UserStatus";
import { IdentityUnavailableError } from "@/context/shared/access/domain/IdentityUnavailableError";
import {
  MALFORMED_RESPONSE_ENVELOPE,
  NETWORK_ERROR,
  REQUEST_TIMEOUT,
} from "@/context/shared/http-client/domain/HttpClient";
import {
  currentSessionTag,
  forgetSessionTag,
} from "@/context/shared/http-client/infrastructure/sessionTag";
import type { HttpClient, ResponseGuard } from "@/context/shared/http-client/domain/HttpClient";
import type { ProblemDetails } from "@/context/shared/error/domain/ProblemDetails";

function problem(status: number, type: string): ProblemDetails {
  return {
    type,
    title: type,
    status,
    instance: "0190ffff-aaaa-7bbb-8ccc-0d1e2f3a4b5c",
    "correlation-id": "0190ffff-aaaa-7bbb-8ccc-0d1e2f3a4b5d",
  };
}

function httpClientGetting(get: HttpClient["get"]): HttpClient {
  return { get, post: vi.fn(), put: vi.fn(), patch: vi.fn(), putRaw: vi.fn(), delete: vi.fn() };
}

function httpClientPosting(post: HttpClient["post"]): HttpClient {
  return { get: vi.fn(), post, put: vi.fn(), patch: vi.fn(), putRaw: vi.fn(), delete: vi.fn() };
}

// Faithful to FetchHttpClient: run the guard against the body, throw a
// MALFORMED_RESPONSE_ENVELOPE HttpError (carrying the 2xx status) when it fails and
// return the body when it passes — so these tests exercise the real `isMeEnvelope`
// guard instead of a mock that hands back a canned value without ever calling it.
function guardingGet(body: unknown): HttpClient["get"] {
  async function get<T>(_url: string, validate?: ResponseGuard<T>): Promise<T> {
    if (validate && !validate(body)) {
      throw new HttpError(problem(HttpStatus.OK, MALFORMED_RESPONSE_ENVELOPE));
    }
    return body as T;
  }
  return get;
}

describe("ApiIdentityRepository.me", () => {
  it("maps a 200 to an ACTIVE identity with backend roles and permissions verbatim", async () => {
    const get = vi.fn().mockResolvedValue({
      data: {
        id: "0190aaaa-bbbb-7ccc-8ddd-0e1f2a3b4c5d",
        email: "a@b.com",
        roles: ["ADMIN", "AUDIT_READER"],
        permissions: ["users.read", "users.invite"],
      },
    });

    const identity = await new ApiIdentityRepository(httpClientGetting(get)).me();

    expect(get).toHaveBeenCalledWith(API_ENDPOINTS.IDENTITY.ME, expect.any(Function));
    expect(identity).toEqual({
      id: "0190aaaa-bbbb-7ccc-8ddd-0e1f2a3b4c5d",
      email: "a@b.com",
      status: UserStatus.ACTIVE,
      roles: ["ADMIN", "AUDIT_READER"],
      permissions: ["users.read", "users.invite"],
    });
  });

  it("carries whether the identity holds an avatar, and nothing about which image it is", async () => {
    const get = vi.fn().mockResolvedValue({
      data: {
        id: "0190aaaa-bbbb-7ccc-8ddd-0e1f2a3b4c5d",
        email: "a@b.com",
        roles: ["ADMIN"],
        permissions: ["users.read"],
        hasAvatar: true,
      },
    });

    const identity = await new ApiIdentityRepository(httpClientGetting(get)).me();

    expect(identity?.hasAvatar).toBe(true);
  });

  it("reads an absent hasAvatar as unknown rather than as none held", async () => {
    const get = vi.fn().mockResolvedValue({
      data: {
        id: "0190aaaa-bbbb-7ccc-8ddd-0e1f2a3b4c5d",
        email: "a@b.com",
        roles: ["ADMIN"],
        permissions: ["users.read"],
      },
    });

    const identity = await new ApiIdentityRepository(httpClientGetting(get)).me();

    expect(identity?.hasAvatar).toBeUndefined();
  });

  it("carries whether the identity holds an enabled second factor, and reads its absence as unknown", async () => {
    const base = {
      id: "0190aaaa-bbbb-7ccc-8ddd-0e1f2a3b4c5d",
      email: "a@b.com",
      roles: ["ADMIN"],
      permissions: ["users.read"],
    };
    const enabled = vi.fn().mockResolvedValue({ data: { ...base, secondFactorEnabled: true } });
    const absent = vi.fn().mockResolvedValue({ data: base });

    expect(
      (await new ApiIdentityRepository(httpClientGetting(enabled)).me())?.secondFactorEnabled,
    ).toBe(true);
    expect(
      (await new ApiIdentityRepository(httpClientGetting(absent)).me())?.secondFactorEnabled,
    ).toBeUndefined();
  });

  it("rejects a body whose secondFactorEnabled is not a boolean", async () => {
    const get = vi.fn().mockImplementation((_url: string, guard: (body: unknown) => boolean) => {
      const body = {
        data: {
          id: "0190aaaa-bbbb-7ccc-8ddd-0e1f2a3b4c5d",
          email: "a@b.com",
          roles: ["ADMIN"],
          permissions: ["users.read"],
          secondFactorEnabled: "yes",
        },
      };
      return guard(body) ? Promise.resolve(body) : Promise.reject(new Error("malformed"));
    });

    await expect(new ApiIdentityRepository(httpClientGetting(get)).me()).rejects.toThrow(
      "malformed",
    );
  });

  it("rejects a body whose hasAvatar is not a boolean", async () => {
    const get = vi.fn().mockImplementation((_url: string, guard: (body: unknown) => boolean) => {
      const body = {
        data: {
          id: "0190aaaa-bbbb-7ccc-8ddd-0e1f2a3b4c5d",
          email: "a@b.com",
          roles: ["ADMIN"],
          permissions: ["users.read"],
          hasAvatar: "yes",
        },
      };
      return guard(body) ? Promise.resolve(body) : Promise.reject(new Error("malformed"));
    });

    await expect(new ApiIdentityRepository(httpClientGetting(get)).me()).rejects.toThrow(
      "malformed",
    );
  });

  const SEVERAL = {
    id: "0190aaaa-bbbb-7ccc-8ddd-0e1f2a3b4c5d",
    email: "a@b.com",
    roles: ["ADMIN"],
    permissions: ["users.read"],
    memberships: [
      { id: "0190aaaa-0000-7000-8000-000000000001", organizationName: "Acme", active: true },
      { id: "0190aaaa-0000-7000-8000-000000000002", organizationName: "Globex", active: false },
    ],
    chooseOrganization: true,
    sessionTag: "0123456789abcdef",
  };

  it("carries where the person may work, and hands on the tag without adopting it", async () => {
    forgetSessionTag();
    const get = vi.fn().mockResolvedValue({ data: SEVERAL });

    const identity = await new ApiIdentityRepository(httpClientGetting(get)).me();

    expect(identity?.memberships).toEqual(SEVERAL.memberships);
    expect(identity?.chooseOrganization).toBe(true);
    expect(identity?.sessionTag).toBe("0123456789abcdef");
    expect(currentSessionTag()).toBeNull();
  });

  it.each([
    { memberships: "Acme" },
    { memberships: [{ id: 1, organizationName: "Acme", active: true }] },
    { memberships: [{ id: "a", organizationName: null, active: true }] },
    { memberships: [{ id: "a", organizationName: "Acme" }] },
    { memberships: [null] },
    { chooseOrganization: "yes" },
    { sessionTag: 7 },
  ])("rejects a body with %j", async (wrong) => {
    const get = vi.fn().mockImplementation((_url: string, guard: (body: unknown) => boolean) => {
      const body = { data: { ...SEVERAL, ...wrong } };
      return guard(body) ? Promise.resolve(body) : Promise.reject(new Error("malformed"));
    });

    await expect(new ApiIdentityRepository(httpClientGetting(get)).me()).rejects.toThrow(
      "malformed",
    );
  });

  // The API publishes permissions for resources this console does not gate on (reading banks, an
  // account's status). They are dropped rather than carried, so the session type keeps meaning what it says.
  it("drops permissions the client does not declare", async () => {
    const get = vi.fn().mockResolvedValue({
      data: {
        id: "0190aaaa-bbbb-7ccc-8ddd-0e1f2a3b4c5d",
        email: "a@b.com",
        roles: ["ADMIN"],
        permissions: ["bank.read", "users.read", "bankAccount.changeStatus"],
      },
    });

    const identity = await new ApiIdentityRepository(httpClientGetting(get)).me();

    expect(identity?.permissions).toEqual(["users.read"]);
  });

  it("keeps auditTrail.read, the permission a record's history section gates on", async () => {
    const get = vi.fn().mockResolvedValue({
      data: {
        id: "0190aaaa-bbbb-7ccc-8ddd-0e1f2a3b4c5d",
        email: "a@b.com",
        roles: ["AUDIT_READER"],
        permissions: ["auditTrail.read"],
      },
    });

    const identity = await new ApiIdentityRepository(httpClientGetting(get)).me();

    expect(identity?.permissions).toEqual(["auditTrail.read"]);
  });

  it("keeps bank.write, the permission the bank logo control gates on", async () => {
    const get = vi.fn().mockResolvedValue({
      data: {
        id: "0190aaaa-bbbb-7ccc-8ddd-0e1f2a3b4c5d",
        email: "a@b.com",
        roles: ["ADMIN"],
        permissions: ["bank.read", "bank.write"],
      },
    });

    const identity = await new ApiIdentityRepository(httpClientGetting(get)).me();

    expect(identity?.permissions).toEqual(["bank.write"]);
  });

  // A wildcard is a client-side convenience the server never emits: `*` is not a permission it can express.
  it("does not invent a wildcard from a full permission set", async () => {
    const get = vi.fn().mockResolvedValue({
      data: {
        id: "0190aaaa-bbbb-7ccc-8ddd-0e1f2a3b4c5d",
        email: "a@b.com",
        roles: ["ADMIN"],
        permissions: [
          "users.read",
          "users.invite",
          "users.changeStatus",
          "users.changeRoles",
          "users.erase",
        ],
      },
    });

    const identity = await new ApiIdentityRepository(httpClientGetting(get)).me();

    expect(identity?.permissions).not.toContain("*");
  });

  it("rejects a body whose permissions are not all strings", async () => {
    const body = {
      data: {
        id: "0190aaaa-bbbb-7ccc-8ddd-0e1f2a3b4c5d",
        email: "a@b.com",
        roles: ["ADMIN"],
        permissions: ["users.read", 42],
      },
    };

    await expect(
      new ApiIdentityRepository(httpClientGetting(guardingGet(body))).me(),
    ).rejects.toThrow(HttpError);
  });

  it("rejects a body with no permissions field", async () => {
    const body = {
      data: {
        id: "0190aaaa-bbbb-7ccc-8ddd-0e1f2a3b4c5d",
        email: "a@b.com",
        roles: ["ADMIN"],
      },
    };

    await expect(
      new ApiIdentityRepository(httpClientGetting(guardingGet(body))).me(),
    ).rejects.toThrow(HttpError);
  });

  it("returns null on a 401 (no live session)", async () => {
    const get = vi
      .fn()
      .mockRejectedValue(new HttpError(problem(HttpStatus.UNAUTHORIZED, "session-expired")));

    const identity = await new ApiIdentityRepository(httpClientGetting(get)).me();

    expect(identity).toBeNull();
  });

  it("rethrows a non-401 HTTP failure (unreachable server is not 'no session')", async () => {
    const boom = new HttpError(problem(HttpStatus.INTERNAL_SERVER_ERROR, "server-error"));
    const get = vi.fn().mockRejectedValue(boom);

    await expect(new ApiIdentityRepository(httpClientGetting(get)).me()).rejects.toBe(boom);
  });

  // Discriminated by status, not type: a gateway's bare 502/503/504 has no RFC 9457 body of ours,
  // and bouncing it to sign-in is the same defect as bouncing the session store's own 503 — the
  // sign-in form sits behind the same gateway.
  it.each([
    [503, "service-unavailable"],
    [503, "about:blank"],
    [502, "about:blank"],
    [504, "about:blank"],
  ])(
    "rejects a %i (%s) with IdentityUnavailableError carrying the HttpError as cause",
    async (status, type) => {
      const boom = new HttpError(problem(status, type));
      const get = vi.fn().mockRejectedValue(boom);

      const outcome = new ApiIdentityRepository(httpClientGetting(get)).me();

      await expect(outcome).rejects.toBeInstanceOf(IdentityUnavailableError);
      await expect(outcome).rejects.toMatchObject({ cause: boom });
    },
  );

  it.each([HttpStatus.INTERNAL_SERVER_ERROR, HttpStatus.NOT_IMPLEMENTED])(
    "rethrows a %i unchanged (only 502, 503 and 504 mean the server could not decide)",
    async (status) => {
      const boom = new HttpError(problem(status, "server-error"));
      const get = vi.fn().mockRejectedValue(boom);

      await expect(new ApiIdentityRepository(httpClientGetting(get)).me()).rejects.toBe(boom);
    },
  );

  it("does not turn a malformed body into IdentityUnavailableError", async () => {
    const outcome = new ApiIdentityRepository(httpClientGetting(guardingGet({ data: null }))).me();

    await expect(outcome).rejects.toBeInstanceOf(HttpError);
    await expect(outcome).rejects.not.toBeInstanceOf(IdentityUnavailableError);
  });

  // The client mints these with status 0: they say the request never got an answer, not that a
  // gateway answered it cannot decide, so they keep the "no live session" path.
  it.each([REQUEST_TIMEOUT, NETWORK_ERROR])(
    "rethrows a client-minted %s unchanged, never as IdentityUnavailableError",
    async (type) => {
      const boom = new HttpError(problem(0, type));
      const get = vi.fn().mockRejectedValue(boom);

      await expect(new ApiIdentityRepository(httpClientGetting(get)).me()).rejects.toBe(boom);
    },
  );

  it("rethrows a non-HTTP transport failure", async () => {
    const boom = new Error("network down");
    const get = vi.fn().mockRejectedValue(boom);

    await expect(new ApiIdentityRepository(httpClientGetting(get)).me()).rejects.toBe(boom);
  });

  it("passes a well-formed { data } envelope through the guard and maps it", async () => {
    const get = guardingGet({
      data: {
        id: "0190aaaa-bbbb-7ccc-8ddd-0e1f2a3b4c5d",
        email: "a@b.com",
        roles: ["ADMIN"],
        permissions: ["users.read"],
      },
    });

    const identity = await new ApiIdentityRepository(httpClientGetting(get)).me();

    expect(identity).toMatchObject({ email: "a@b.com", roles: ["ADMIN"] });
  });

  it("rejects a flat body with no { data } envelope as malformed", async () => {
    // /me answers with the { data } envelope; a flat object is not a valid identity response.
    const get = guardingGet({
      id: "0190aaaa-bbbb-7ccc-8ddd-0e1f2a3b4c5d",
      email: "a@b.com",
      roles: ["ADMIN"],
      permissions: ["users.read"],
    });

    await expect(new ApiIdentityRepository(httpClientGetting(get)).me()).rejects.toMatchObject({
      problem: { type: MALFORMED_RESPONSE_ENVELOPE },
    });
  });

  it("rejects an envelope whose data is null", async () => {
    const get = guardingGet({ data: null });

    await expect(new ApiIdentityRepository(httpClientGetting(get)).me()).rejects.toMatchObject({
      problem: { type: MALFORMED_RESPONSE_ENVELOPE },
    });
  });

  it("rejects an envelope whose roles holds a non-string", async () => {
    const get = guardingGet({
      data: {
        id: "0190aaaa-bbbb-7ccc-8ddd-0e1f2a3b4c5d",
        email: "a@b.com",
        roles: ["ADMIN", 7],
        permissions: ["users.read"],
      },
    });

    await expect(new ApiIdentityRepository(httpClientGetting(get)).me()).rejects.toMatchObject({
      problem: { type: MALFORMED_RESPONSE_ENVELOPE },
    });
  });
});

describe("ApiIdentityRepository.changePassword", () => {
  const COMMAND = { currentPassword: "old-password", newPassword: "new-password-1" };

  it("posts both passwords to the credential endpoint and resolves on the 204", async () => {
    const post = vi.fn().mockResolvedValue(undefined);

    await expect(
      new ApiIdentityRepository(httpClientPosting(post)).changePassword(COMMAND),
    ).resolves.toBe(PasswordChange.SIGNED_IN);

    expect(post).toHaveBeenCalledWith(API_ENDPOINTS.IDENTITY.CHANGE_PASSWORD, COMMAND);
  });

  it("tells a person suspended meanwhile apart, and leaves no marker of a new cookie", async () => {
    localStorage.removeItem("erpify:credential-replaced");
    const post = vi.fn().mockResolvedValue({ data: { reason: "access-suspended" } });

    await expect(
      new ApiIdentityRepository(httpClientPosting(post)).changePassword(COMMAND),
    ).resolves.toBe(PasswordChange.ACCESS_SUSPENDED);
    expect(localStorage.getItem("erpify:credential-replaced")).toBeNull();
  });

  it("leaves a marker that this browser replaced its credential, and only when the change succeeded", async () => {
    localStorage.removeItem("erpify:credential-replaced");
    const refused = vi
      .fn()
      .mockRejectedValue(new HttpError(problem(HttpStatus.FORBIDDEN, "invalid-current-password")));

    await expect(
      new ApiIdentityRepository(httpClientPosting(refused)).changePassword(COMMAND),
    ).rejects.toBeInstanceOf(HttpError);
    expect(localStorage.getItem("erpify:credential-replaced")).toBeNull();

    await new ApiIdentityRepository(
      httpClientPosting(vi.fn().mockResolvedValue(undefined)),
    ).changePassword(COMMAND);
    expect(localStorage.getItem("erpify:credential-replaced")).not.toBeNull();
    localStorage.removeItem("erpify:credential-replaced");
  });

  // No response guard: the 204 carries no body, so passing one would reject every success.
  it("applies no response guard to the empty 204 body", async () => {
    const post = vi.fn().mockResolvedValue(undefined);

    await new ApiIdentityRepository(httpClientPosting(post)).changePassword(COMMAND);

    expect(post).toHaveBeenCalledWith(expect.any(String), expect.any(Object));
    expect(post.mock.calls[0]).toHaveLength(2);
  });

  // A wrong current password is a 403, not a 401: mapping it to "no session" (as `me()`
  // does) would sign the user out for a typo, so every failure propagates verbatim.
  it("propagates a 403 invalid-current-password instead of swallowing it", async () => {
    const boom = new HttpError(problem(HttpStatus.FORBIDDEN, "invalid-current-password"));
    const post = vi.fn().mockRejectedValue(boom);

    await expect(
      new ApiIdentityRepository(httpClientPosting(post)).changePassword(COMMAND),
    ).rejects.toBe(boom);
  });

  it("propagates a 401 rather than resolving as it does for /me", async () => {
    const boom = new HttpError(problem(HttpStatus.UNAUTHORIZED, "session-expired"));
    const post = vi.fn().mockRejectedValue(boom);

    await expect(
      new ApiIdentityRepository(httpClientPosting(post)).changePassword(COMMAND),
    ).rejects.toBe(boom);
  });
});
