import { describe, expect, it, vi } from "vitest";
import { ApiLoginRepository } from "@/context/backoffice/user/infrastructure/ApiLoginRepository";
import { ApiResetPasswordRepository } from "@/context/backoffice/user/infrastructure/ApiResetPasswordRepository";
import { ApiRedeemRecoverySecretRepository } from "@/context/backoffice/user/infrastructure/ApiRedeemRecoverySecretRepository";
import { LoginOutcomeKind } from "@/context/backoffice/user/domain/LoginOutcome";
import { ResetPasswordOutcomeKind } from "@/context/backoffice/user/domain/ResetPasswordOutcome";
import { RedeemRecoverySecretOutcomeKind } from "@/context/backoffice/user/domain/RedeemRecoverySecretOutcome";
import { HttpError } from "@/context/shared/http-client/domain/HttpError";
import { HttpStatus } from "@/context/shared/http-client/domain/HttpStatus";
import type { HttpClient } from "@/context/shared/http-client/domain/HttpClient";

/**
 * The second step's own budget (`second_factor_code_per_identity`) answers 429 `rate-limited`, and a refused code is
 * the uniform 401 `unauthenticated` — read by type, so another 401 is never mistaken for a refused code.
 */
function refusal(status: number, type: string): HttpError {
  return new HttpError({
    type,
    title: type,
    status,
    instance: "0190ffff-aaaa-7bbb-8ccc-0d1e2f3a4b5c",
    "correlation-id": "0190ffff-aaaa-7bbb-8ccc-0d1e2f3a4b5d",
  });
}

const RATE_LIMITED = () => refusal(HttpStatus.TOO_MANY_REQUESTS, "rate-limited");
const OTHER_401 = () => refusal(HttpStatus.UNAUTHORIZED, "session-expired");

function posting(post: HttpClient["post"]): HttpClient {
  return { get: vi.fn(), post, put: vi.fn(), patch: vi.fn(), putRaw: vi.fn(), delete: vi.fn() };
}

describe("the second step's budget and the type of its refusal", () => {
  it("reads a 429 to a code as the code budget, and keeps a 429 to the password alone neutral", async () => {
    const post = vi.fn().mockRejectedValue(RATE_LIMITED());
    const repo = new ApiLoginRepository(posting(post));

    expect((await repo.login({ email: "a@b.com", password: "pw", code: "123456" })).kind).toBe(
      LoginOutcomeKind.RATE_LIMITED,
    );
    expect((await repo.login({ email: "a@b.com", password: "pw" })).kind).toBe(
      LoginOutcomeKind.INVALID_CREDENTIALS,
    );
  });

  it("reads a 429 on the reset and the redemption as rate-limited", async () => {
    const post = vi.fn().mockRejectedValue(RATE_LIMITED());
    const reset = new ApiResetPasswordRepository(posting(post));
    const redeem = new ApiRedeemRecoverySecretRepository(posting(post));

    expect((await reset.reset({ token: "t", password: "p", code: "123456" })).kind).toBe(
      ResetPasswordOutcomeKind.RATE_LIMITED,
    );
    expect((await redeem.redeem("s", "123456")).kind).toBe(
      RedeemRecoverySecretOutcomeKind.RATE_LIMITED,
    );
  });

  it("reads only the uniform 401 to a code as a refused code; any other 401 is not one", async () => {
    const post = vi.fn().mockRejectedValue(OTHER_401());

    await expect(
      new ApiResetPasswordRepository(posting(post)).reset({ token: "t", password: "p", code: "1" }),
    ).rejects.toBeInstanceOf(HttpError);
    await expect(
      new ApiRedeemRecoverySecretRepository(posting(post)).redeem("s", "1"),
    ).rejects.toBeInstanceOf(HttpError);
  });
});
