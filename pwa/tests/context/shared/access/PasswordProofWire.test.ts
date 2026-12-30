import { describe, expect, it, vi } from "vitest";
import { ApiChangeUserRolesRepository } from "@/context/backoffice/user/infrastructure/ApiChangeUserRolesRepository";
import { ApiChangeUserStatusRepository } from "@/context/backoffice/user/infrastructure/ApiChangeUserStatusRepository";
import { ApiEraseIdentityRepository } from "@/context/backoffice/user/infrastructure/ApiEraseIdentityRepository";
import { ApiRemoveUserFromOrganizationRepository } from "@/context/backoffice/user/infrastructure/ApiRemoveUserFromOrganizationRepository";
import { ApiDocumentEraser } from "@/context/shared/documents/infrastructure/ApiDocumentEraser";
import { ApiRecoverySecretRepository } from "@/context/shared/access/infrastructure/ApiRecoverySecretRepository";
import { ApiIdentityRepository } from "@/context/shared/access/infrastructure/ApiIdentityRepository";
import { ErasureReason } from "@/context/shared/documents/domain/DocumentEraser";
import { Role } from "@/context/shared/access/domain/Role";
import { UserStatus } from "@/context/shared/access/domain/UserStatus";
import type { HttpClient } from "@/context/shared/http-client/domain/HttpClient";

/**
 * Every port that re-proves the caller's password carries the caller's second-factor code beside it, in the body:
 * one case per adapter, so an adapter that rebuilt its body by hand and dropped the code reds here.
 */
const USER_ID = "0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5e";
const PROOF = { currentPassword: "callerPassword1", code: "123456" };
const USER = {
  data: {
    id: USER_ID,
    email: "mallory@erpify.test",
    status: "ACTIVE",
    roles: ["VIEWER"],
    createdAt: "2026-01-01T00:00:00+00:00",
    updatedAt: "2026-01-02T00:00:00+00:00",
  },
};

function client(): HttpClient {
  return {
    get: vi.fn(),
    post: vi.fn().mockResolvedValue({ data: { secret: "s", mintedAt: "a", expiresAt: "b" } }),
    put: vi.fn(),
    patch: vi.fn().mockResolvedValue(USER),
    putRaw: vi.fn(),
    delete: vi.fn(),
  };
}

function body(call: unknown[] | undefined): unknown {
  return call?.[1];
}

describe("the second-factor code reaches the body of every re-proof", () => {
  it("roles", async () => {
    const http = client();
    await new ApiChangeUserRolesRepository(http).changeRoles(USER_ID, [Role.VIEWER], PROOF);
    expect(body(vi.mocked(http.patch).mock.calls[0])).toEqual({ roles: [Role.VIEWER], ...PROOF });
  });

  it("status", async () => {
    const http = client();
    await new ApiChangeUserStatusRepository(http).changeStatus(
      USER_ID,
      UserStatus.SUSPENDED,
      PROOF,
    );
    expect(body(vi.mocked(http.patch).mock.calls[0])).toEqual({
      status: UserStatus.SUSPENDED,
      ...PROOF,
    });
  });

  it("identity erasure", async () => {
    const http = client();
    await new ApiEraseIdentityRepository(http).erase(USER_ID, PROOF);
    expect(body(vi.mocked(http.post).mock.calls[0])).toEqual(PROOF);
  });

  it("removal from the organization", async () => {
    const http = client();
    await new ApiRemoveUserFromOrganizationRepository(http).remove(USER_ID, PROOF);
    expect(body(vi.mocked(http.post).mock.calls[0])).toEqual(PROOF);
  });

  it("document erasure", async () => {
    const http = client();
    await new ApiDocumentEraser(http).erase(USER_ID, ErasureReason.UPLOADED_IN_ERROR, PROOF);
    expect(body(vi.mocked(http.post).mock.calls[0])).toEqual({
      reason: ErasureReason.UPLOADED_IN_ERROR,
      ...PROOF,
    });
  });

  it("recovery-secret mint and revoke", async () => {
    const http = client();
    const repository = new ApiRecoverySecretRepository(http);
    await repository.mint(PROOF);
    await repository.revoke(PROOF);
    expect(body(vi.mocked(http.post).mock.calls[0])).toEqual(PROOF);
    expect(body(vi.mocked(http.post).mock.calls[1])).toEqual(PROOF);
  });

  it("password change", async () => {
    const http = client();
    await new ApiIdentityRepository(http).changePassword({
      ...PROOF,
      newPassword: "new-password-1",
    });
    expect(body(vi.mocked(http.post).mock.calls[0])).toEqual({
      ...PROOF,
      newPassword: "new-password-1",
    });
  });
});
