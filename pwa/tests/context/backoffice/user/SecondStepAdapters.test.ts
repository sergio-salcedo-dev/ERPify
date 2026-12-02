import { describe, expect, it, vi } from "vitest";
import { ApiLoginRepository } from "@/context/backoffice/user/infrastructure/ApiLoginRepository";
import { ApiResetPasswordRepository } from "@/context/backoffice/user/infrastructure/ApiResetPasswordRepository";
import { ApiRedeemRecoverySecretRepository } from "@/context/backoffice/user/infrastructure/ApiRedeemRecoverySecretRepository";
import { LoginOutcomeKind } from "@/context/backoffice/user/domain/LoginOutcome";
import { ResetPasswordOutcomeKind } from "@/context/backoffice/user/domain/ResetPasswordOutcome";
import { RedeemRecoverySecretOutcomeKind } from "@/context/backoffice/user/domain/RedeemRecoverySecretOutcome";
import { HttpError } from "@/context/shared/http-client/domain/HttpError";
import { HttpStatus } from "@/context/shared/http-client/domain/HttpStatus";
import { API_ENDPOINTS } from "@/context/shared/http-client/infrastructure/ApiEndpoints";
import type { HttpClient } from "@/context/shared/http-client/domain/HttpClient";

/**
 * The three flows that present a credential before any session exists answer a correct one, for an identity holding
 * an enabled second factor, with 401 `second-factor-required`; the client repeats the SAME request with `code`, and a
 * refused code is the uniform 401 a wrong credential gets (`docs/api-error-contract.md`, "Second step").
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

const REQUIRED = () => refusal(HttpStatus.UNAUTHORIZED, "second-factor-required");
const UNIFORM_401 = () => refusal(HttpStatus.UNAUTHORIZED, "unauthenticated");

function posting(post: HttpClient["post"]): HttpClient {
  return { get: vi.fn(), post, put: vi.fn(), patch: vi.fn(), putRaw: vi.fn(), delete: vi.fn() };
}

describe("ApiLoginRepository — second step", () => {
  it("routes 401 second-factor-required to its own outcome, apart from a wrong password", async () => {
    const post = vi.fn().mockRejectedValueOnce(REQUIRED()).mockRejectedValueOnce(UNIFORM_401());
    const repo = new ApiLoginRepository(posting(post));

    expect((await repo.login({ email: "a@b.com", password: "pw" })).kind).toBe(
      LoginOutcomeKind.SECOND_FACTOR_REQUIRED,
    );
    expect((await repo.login({ email: "a@b.com", password: "pw", code: "1" })).kind).toBe(
      LoginOutcomeKind.INVALID_CREDENTIALS,
    );
  });

  it("sends the code beside the credentials, trimmed, and leaves a blank one out", async () => {
    const post = vi.fn().mockResolvedValue(undefined);
    const repo = new ApiLoginRepository(posting(post));

    await repo.login({ email: "a@b.com", password: "pw", code: " 123456 " });
    await repo.login({ email: "a@b.com", password: "pw", code: "  " });

    expect(post).toHaveBeenNthCalledWith(1, API_ENDPOINTS.BACKOFFICE.LOGIN, {
      email: "a@b.com",
      password: "pw",
      code: "123456",
    });
    expect(post).toHaveBeenNthCalledWith(2, API_ENDPOINTS.BACKOFFICE.LOGIN, {
      email: "a@b.com",
      password: "pw",
    });
  });
});

describe("ApiResetPasswordRepository — second step", () => {
  const COMMAND = { token: "opaque-reset-token", password: "a-strong-password" };

  it("asks for a code on second-factor-required and reads a 401 to a code as its refusal", async () => {
    const post = vi.fn().mockRejectedValueOnce(REQUIRED()).mockRejectedValueOnce(UNIFORM_401());
    const repo = new ApiResetPasswordRepository(posting(post));

    expect((await repo.reset(COMMAND)).kind).toBe(ResetPasswordOutcomeKind.SECOND_FACTOR_REQUIRED);
    expect((await repo.reset({ ...COMMAND, code: "123456" })).kind).toBe(
      ResetPasswordOutcomeKind.SECOND_FACTOR_REFUSED,
    );
    expect(post).toHaveBeenLastCalledWith(
      API_ENDPOINTS.BACKOFFICE.RESET_PASSWORD,
      { ...COMMAND, code: "123456" },
      undefined,
      expect.objectContaining({ headers: expect.any(Object) }),
    );
  });

  it("does not read a 401 to a request without a code as a refused code", async () => {
    const post = vi.fn().mockRejectedValue(UNIFORM_401());

    await expect(
      new ApiResetPasswordRepository(posting(post)).reset(COMMAND),
    ).rejects.toBeInstanceOf(HttpError);
  });
});

describe("ApiRedeemRecoverySecretRepository — second step", () => {
  it("asks for a code on second-factor-required and reads a 401 to a code as its refusal", async () => {
    const post = vi.fn().mockRejectedValueOnce(REQUIRED()).mockRejectedValueOnce(UNIFORM_401());
    const repo = new ApiRedeemRecoverySecretRepository(posting(post));

    expect((await repo.redeem("sel.ver")).kind).toBe(
      RedeemRecoverySecretOutcomeKind.SECOND_FACTOR_REQUIRED,
    );
    expect((await repo.redeem("sel.ver", "7KQ2-M9XH-4TVA")).kind).toBe(
      RedeemRecoverySecretOutcomeKind.SECOND_FACTOR_REFUSED,
    );
    expect(post).toHaveBeenNthCalledWith(
      1,
      API_ENDPOINTS.BACKOFFICE.RECOVERY_REDEEM,
      { secret: "sel.ver" },
      undefined,
      expect.anything(),
    );
    expect(post).toHaveBeenNthCalledWith(
      2,
      API_ENDPOINTS.BACKOFFICE.RECOVERY_REDEEM,
      { secret: "sel.ver", code: "7KQ2-M9XH-4TVA" },
      undefined,
      expect.anything(),
    );
  });

  it("does not read a 401 to a request without a code as a refused code", async () => {
    const post = vi.fn().mockRejectedValue(UNIFORM_401());

    await expect(
      new ApiRedeemRecoverySecretRepository(posting(post)).redeem("sel.ver"),
    ).rejects.toBeInstanceOf(HttpError);
  });
});
