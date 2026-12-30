import { afterEach, describe, expect, it, vi } from "vitest";
import { ApiSecondFactorRepository } from "@/context/shared/access/infrastructure/ApiSecondFactorRepository";
import { passwordProofBody } from "@/context/shared/access/infrastructure/passwordProofBody";
import { API_ENDPOINTS } from "@/context/shared/http-client/infrastructure/ApiEndpoints";
import type { HttpClient } from "@/context/shared/http-client/domain/HttpClient";

const SECRET = "JBSWY3DPEHPK3PXP";
const URI = `otpauth://totp/ERPify:a%40b.com?secret=${SECRET}&issuer=ERPify`;
const CODES = Array.from({ length: 10 }, (_, i) => `AAAA-BBBB-${String(i).padStart(4, "0")}`);

type Guard = (body: unknown) => boolean;

function posting(post: HttpClient["post"]): HttpClient {
  return { get: vi.fn(), post, put: vi.fn(), patch: vi.fn(), putRaw: vi.fn(), delete: vi.fn() };
}

afterEach(() => {
  localStorage.clear();
});

describe("passwordProofBody", () => {
  it("sends a code only when one was typed, trimmed", () => {
    expect(passwordProofBody({ currentPassword: "pw" })).toEqual({ currentPassword: "pw" });
    expect(passwordProofBody({ currentPassword: "pw", code: "   " })).toEqual({
      currentPassword: "pw",
    });
    expect(passwordProofBody({ currentPassword: "pw", code: " 123456 " })).toEqual({
      currentPassword: "pw",
      code: "123456",
    });
  });
});

describe("ApiSecondFactorRepository", () => {
  it("enrol() posts the proof and returns the secret pair the 201 carries once", async () => {
    const post = vi.fn().mockResolvedValue({ data: { secret: SECRET, provisioningUri: URI } });

    const enrolment = await new ApiSecondFactorRepository(posting(post)).enrol({
      currentPassword: "pw",
    });

    expect(enrolment).toEqual({ secret: SECRET, provisioningUri: URI });
    expect(post).toHaveBeenCalledWith(
      API_ENDPOINTS.IDENTITY.SECOND_FACTOR_ENROL,
      { currentPassword: "pw" },
      expect.any(Function),
    );
  });

  it("enrol()'s guard refuses a pair missing a half or carrying a URI that is not otpauth://", async () => {
    const post = vi.fn().mockResolvedValue({ data: { secret: SECRET, provisioningUri: URI } });
    await new ApiSecondFactorRepository(posting(post)).enrol({ currentPassword: "pw" });
    const guard = post.mock.calls[0][2] as Guard;

    expect(guard({ data: { secret: SECRET, provisioningUri: URI } })).toBe(true);
    expect(guard({ data: { secret: SECRET } })).toBe(false);
    expect(guard({ data: { secret: "", provisioningUri: URI } })).toBe(false);
    expect(guard({ data: { secret: SECRET, provisioningUri: "javascript:alert(1)" } })).toBe(false);
  });

  it("confirm() posts the code alone, returns the recovery codes and marks the replaced cookie", async () => {
    const post = vi.fn().mockResolvedValue({
      data: { enabledAt: "2026-12-01T10:00:00+00:00", recoveryCodes: CODES },
    });

    const enabled = await new ApiSecondFactorRepository(posting(post)).confirm(" 123456 ");

    expect(enabled.recoveryCodes).toEqual(CODES);
    expect(post).toHaveBeenCalledWith(
      API_ENDPOINTS.IDENTITY.SECOND_FACTOR_CONFIRM,
      { code: "123456" },
      expect.any(Function),
    );
    // The activation ends every session and signs this device back in on a new cookie.
    expect(localStorage.getItem("erpify:credential-replaced")).not.toBeNull();
    const guard = post.mock.calls[0][2] as Guard;
    expect(guard({ data: { enabledAt: "x", recoveryCodes: [] } })).toBe(false);
  });

  it("confirm() keeps the codes of somebody suspended meanwhile, whose cookie nothing replaced", async () => {
    localStorage.clear();
    const post = vi.fn().mockResolvedValue({
      data: {
        enabledAt: "2026-12-01T10:00:00+00:00",
        recoveryCodes: CODES,
        reason: "access-suspended",
      },
    });

    const enabled = await new ApiSecondFactorRepository(posting(post)).confirm("123456");

    expect(enabled.recoveryCodes).toEqual(CODES);
    expect(enabled.accessSuspended).toBe(true);
    expect(localStorage.getItem("erpify:credential-replaced")).toBeNull();
  });

  it("regenerateRecoveryCodes() posts the password and the code and returns the new set", async () => {
    const post = vi.fn().mockResolvedValue({ data: { recoveryCodes: CODES } });

    const codes = await new ApiSecondFactorRepository(posting(post)).regenerateRecoveryCodes({
      currentPassword: "pw",
      code: "123456",
    });

    expect(codes).toEqual(CODES);
    expect(post).toHaveBeenCalledWith(
      API_ENDPOINTS.IDENTITY.SECOND_FACTOR_RECOVERY_CODES,
      { currentPassword: "pw", code: "123456" },
      expect.any(Function),
    );
  });

  it("disable() posts the password and the code, in the body only", async () => {
    const post = vi.fn().mockResolvedValue(undefined);

    await new ApiSecondFactorRepository(posting(post)).disable({
      currentPassword: "pw",
      code: "AAAA-BBBB-0001",
    });

    expect(post).toHaveBeenCalledWith(API_ENDPOINTS.IDENTITY.SECOND_FACTOR_DISABLE, {
      currentPassword: "pw",
      code: "AAAA-BBBB-0001",
    });
  });
});
