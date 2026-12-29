import { afterEach, describe, expect, it, vi } from "vitest";
import { ApiAcceptInvitationRepository } from "@/context/backoffice/user/infrastructure/ApiAcceptInvitationRepository";
import { ApiLoginRepository } from "@/context/backoffice/user/infrastructure/ApiLoginRepository";
import { ApiRedeemRecoverySecretRepository } from "@/context/backoffice/user/infrastructure/ApiRedeemRecoverySecretRepository";
import { ApiResetPasswordRepository } from "@/context/backoffice/user/infrastructure/ApiResetPasswordRepository";
import { ApiIdentityRepository } from "@/context/shared/access/infrastructure/ApiIdentityRepository";
import { ApiSecondFactorRepository } from "@/context/shared/access/infrastructure/ApiSecondFactorRepository";
import { ApiSessionsRepository } from "@/context/shared/access/infrastructure/ApiSessionsRepository";
import { oneSessionChangeAtATime } from "@/context/shared/access/infrastructure/sessionChange";
import type { HttpClient } from "@/context/shared/http-client/domain/HttpClient";
import { API_ENDPOINTS } from "@/context/shared/http-client/infrastructure/ApiEndpoints";

const SIGN_OUT = API_ENDPOINTS.IDENTITY.SESSIONS_REVOKE_CURRENT;
const PASSWORDS = { currentPassword: "a", newPassword: "b" };

afterEach(() => {
  vi.unstubAllGlobals();
});

describe("a sign-out pressed while the session is being replaced", () => {
  it.each<[string, (client: HttpClient) => Promise<unknown>]>([
    ["a password change", (c) => new ApiIdentityRepository(c).changePassword(PASSWORDS)],
    ["a second-factor confirmation", (c) => new ApiSecondFactorRepository(c).confirm("123456")],
    [
      "a password reset",
      (c) => new ApiResetPasswordRepository(c).reset({ token: "t", password: "p" }),
    ],
    [
      "an accepted invitation",
      (c) => new ApiAcceptInvitationRepository(c).accept({ token: "t", password: "p" }),
    ],
    ["a redeemed recovery secret", (c) => new ApiRedeemRecoverySecretRepository(c).redeem("s")],
    [
      "a change of organization",
      (c) =>
        new ApiSessionsRepository(c).switchOrganization({
          id: "m",
          organizationName: "Sur",
          active: false,
        }),
    ],
    ["a sign-in", (c) => new ApiLoginRepository(c).login({ email: "e", password: "p" })],
  ])("waits for %s to be answered", async (_label, replace) => {
    let answer!: () => void;
    const post = vi
      .fn()
      .mockImplementationOnce(() => new Promise<void>((resolve) => (answer = resolve)))
      .mockResolvedValue(undefined);
    const client = { post } as unknown as HttpClient;

    // What the change makes of an empty answer is its own affair.
    const replaced = replace(client).catch(() => undefined);
    await vi.waitFor(() => expect(post).toHaveBeenCalledTimes(1));
    const signedOut = new ApiSessionsRepository(client).revokeCurrent();
    await new Promise((resolve) => setTimeout(resolve, 0));
    expect(post).toHaveBeenCalledTimes(1);

    answer();
    await Promise.all([replaced, signedOut]);
    expect(post.mock.calls[1]?.[0]).toBe(SIGN_OUT);
  });
});

describe("oneSessionChangeAtATime", () => {
  it("waits for the other tabs too, where the browser has a lock for them", async () => {
    const request = vi.fn((_name: string, run: () => Promise<string>) => run());
    vi.stubGlobal("navigator", { locks: { request } });

    await expect(oneSessionChangeAtATime(async () => "first")).resolves.toBe("first");
    await oneSessionChangeAtATime(async () => "second");

    // One name for every tab and every change: two names would be two queues.
    expect(new Set(request.mock.calls.map(([name]) => name)).size).toBe(1);
  });

  it("goes on after a change that failed, which reports to its own caller", async () => {
    vi.stubGlobal("navigator", {});
    const failed = oneSessionChangeAtATime(async () => {
      throw new Error("refused");
    });
    const next = oneSessionChangeAtATime(async () => "next");

    await expect(failed).rejects.toThrow("refused");
    await expect(next).resolves.toBe("next");
  });
});
