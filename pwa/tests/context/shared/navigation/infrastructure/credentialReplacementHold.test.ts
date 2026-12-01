import { beforeEach, describe, expect, it, vi } from "vitest";
import {
  deferCredentialReplacementReload,
  holdCredentialReplacementReload,
  resetCredentialReplacementForTests,
} from "@/context/shared/navigation/infrastructure/credentialReplacement";

describe("credentialReplacement — holding the reload", () => {
  beforeEach(() => resetCredentialReplacementForTests());

  it("keeps nothing when no surface holds the reload", () => {
    expect(deferCredentialReplacementReload(vi.fn())).toBe(false);
  });

  it("keeps the reload while held and runs it once, on the last release", () => {
    const reload = vi.fn();
    const first = holdCredentialReplacementReload();
    const second = holdCredentialReplacementReload();

    expect(deferCredentialReplacementReload(reload)).toBe(true);
    first();
    expect(reload).not.toHaveBeenCalled();
    second();
    expect(reload).toHaveBeenCalledTimes(1);

    second();
    expect(reload).toHaveBeenCalledTimes(1);
  });

  it("releases without reloading when no 401 asked for one", () => {
    const release = holdCredentialReplacementReload();
    release();

    expect(deferCredentialReplacementReload(vi.fn())).toBe(false);
  });
});
