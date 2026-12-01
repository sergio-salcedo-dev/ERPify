import { describe, expect, it, vi } from "vitest";
import { ApiResetSecondFactorRepository } from "@/context/backoffice/user/infrastructure/ApiResetSecondFactorRepository";
import { ResetUserSecondFactor } from "@/context/backoffice/user/application/ResetUserSecondFactor";
import type { ResetSecondFactorRepository } from "@/context/backoffice/user/domain/ResetSecondFactorRepository";
import { API_ENDPOINTS } from "@/context/shared/http-client/infrastructure/ApiEndpoints";
import type { HttpClient } from "@/context/shared/http-client/domain/HttpClient";

const USER_ID = "0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5e";

function posting(post: HttpClient["post"]): HttpClient {
  return { get: vi.fn(), post, put: vi.fn(), patch: vi.fn(), putRaw: vi.fn(), delete: vi.fn() };
}

describe("ApiResetSecondFactorRepository", () => {
  it("posts the caller's proof to the target's reset path and claims no confirmation it was not given", async () => {
    const post = vi.fn().mockResolvedValue(undefined);

    await new ApiResetSecondFactorRepository(posting(post)).reset(USER_ID, {
      proof: { currentPassword: "callerPassword1" },
      confirmLockedFactor: false,
    });

    expect(post).toHaveBeenCalledWith(API_ENDPOINTS.BACKOFFICE.USERS.RESET_SECOND_FACTOR(USER_ID), {
      currentPassword: "callerPassword1",
    });
    expect(API_ENDPOINTS.BACKOFFICE.USERS.RESET_SECOND_FACTOR(USER_ID)).toBe(
      `/api/v1/backoffice/users/${USER_ID}/second-factor/reset`,
    );
  });

  it("carries the caller's own code and the explicit yes for a locked factor", async () => {
    const post = vi.fn().mockResolvedValue(undefined);

    await new ApiResetSecondFactorRepository(posting(post)).reset(USER_ID, {
      proof: { currentPassword: "callerPassword1", code: "123456" },
      confirmLockedFactor: true,
    });

    expect(post).toHaveBeenCalledWith(expect.any(String), {
      currentPassword: "callerPassword1",
      code: "123456",
      confirmLockedFactor: true,
    });
  });

  it("encodes the target id in the path", () => {
    expect(API_ENDPOINTS.BACKOFFICE.USERS.RESET_SECOND_FACTOR("a/b")).toBe(
      "/api/v1/backoffice/users/a%2Fb/second-factor/reset",
    );
  });
});

describe("ResetUserSecondFactor", () => {
  it("hands the command to the port unchanged", async () => {
    const reset = vi.fn().mockResolvedValue(undefined);
    const repository: ResetSecondFactorRepository = { reset };
    const command = { proof: { currentPassword: "pw" }, confirmLockedFactor: false };

    await new ResetUserSecondFactor(repository).run(USER_ID, command);

    expect(reset).toHaveBeenCalledWith(USER_ID, command);
  });
});
