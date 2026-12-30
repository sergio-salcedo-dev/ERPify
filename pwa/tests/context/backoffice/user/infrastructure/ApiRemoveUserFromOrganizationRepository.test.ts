import { describe, expect, it, vi } from "vitest";
import { RemoveUserFromOrganization } from "@/context/backoffice/user/application/RemoveUserFromOrganization";
import { ApiRemoveUserFromOrganizationRepository } from "@/context/backoffice/user/infrastructure/ApiRemoveUserFromOrganizationRepository";
import type { HttpClient } from "@/context/shared/http-client/domain/HttpClient";

const USER_ID = "0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5c";
const PROOF = { currentPassword: "the-callers-current-password", code: "123456" };

function httpClient(): HttpClient {
  return {
    get: vi.fn(),
    post: vi.fn(),
    put: vi.fn(),
    patch: vi.fn(),
    putRaw: vi.fn(),
    delete: vi.fn(),
  };
}

function removal(client: HttpClient): RemoveUserFromOrganization {
  return new RemoveUserFromOrganization(new ApiRemoveUserFromOrganizationRepository(client));
}

describe("ApiRemoveUserFromOrganizationRepository", () => {
  it("POSTs the caller's proof to the person's remove action and tells nothing of the outcome", async () => {
    const client = httpClient();
    vi.mocked(client.post).mockResolvedValue(undefined);

    await expect(removal(client).run(USER_ID, PROOF)).resolves.toBeUndefined();

    expect(client.post).toHaveBeenCalledWith(`/api/v1/backoffice/users/${USER_ID}/remove`, PROOF);
  });

  it("lets a refusal through", async () => {
    const client = httpClient();
    const refusal = new Error("refused");
    vi.mocked(client.post).mockRejectedValue(refusal);

    await expect(removal(client).run(USER_ID, PROOF)).rejects.toBe(refusal);
  });
});
