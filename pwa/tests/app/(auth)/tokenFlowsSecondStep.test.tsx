import { describe, expect, it, vi, beforeEach } from "vitest";
import { screen, fireEvent, waitFor } from "@testing-library/react";
import { renderWithIntl } from "../../_intl";
import {
  ResetPasswordOutcomeKind,
  type ResetPasswordOutcome,
} from "@/context/backoffice/user/domain/ResetPasswordOutcome";
import {
  RedeemRecoverySecretOutcomeKind,
  type RedeemRecoverySecretOutcome,
} from "@/context/backoffice/user/domain/RedeemRecoverySecretOutcome";
import { SIGNED_IN_SESSION } from "./_session";

const push = vi.fn();
vi.mock("next/navigation", () => ({
  useSearchParams: () => new URLSearchParams(window.location.search),
  useRouter: () => ({ push: (...args: unknown[]) => push(...args), replace: vi.fn() }),
}));

const login = vi.fn();
vi.mock("@/context/shared/access/application/useSession", () => ({
  useSession: () => ({ login: (...args: unknown[]) => login(...args), status: "unauthenticated" }),
}));

vi.mock("@/context/shared/connectivity/infrastructure/useOnlineStatus", () => ({
  useOnlineStatus: () => true,
}));

vi.mock("@/context/shared/notification/infrastructure/Toast", () => ({
  toastNotifier: { success: vi.fn(), error: vi.fn(), info: vi.fn(), warning: vi.fn() },
}));

// One outcome per call, in order: the first answers the credential, the next ones the code.
const resetOutcomes: ResetPasswordOutcome[] = [];
const redeemOutcomes: RedeemRecoverySecretOutcome[] = [];
const repoReset = vi.fn(
  async (_command: unknown): Promise<ResetPasswordOutcome> =>
    resetOutcomes.shift() ?? { kind: ResetPasswordOutcomeKind.SECOND_FACTOR_REFUSED },
);
const repoRedeem = vi.fn(
  async (_secret: string, _code?: string): Promise<RedeemRecoverySecretOutcome> =>
    redeemOutcomes.shift() ?? { kind: RedeemRecoverySecretOutcomeKind.SECOND_FACTOR_REFUSED },
);
vi.mock("@/context/shared/dependency-injection/infrastructure/Container", () => ({
  container: {
    get: () => ({
      reset: (command: unknown) => repoReset(command),
      redeem: (secret: string, code?: string) => repoRedeem(secret, code),
    }),
  },
}));

import { ResetPasswordForm } from "@/app/(auth)/_components/ResetPasswordForm";
import { RecoveryRedeemForm } from "@/app/(auth)/_components/RecoveryRedeemForm";

const TOKEN = "0190b1c2-d3e4-7f5a-8b6c-1d2e3f4a5b60.super-secret-verifier";
const SECRET = "0190b1c2d3e47f5a8b6c1d2e3f4a5b60.super-secret-verifier";

async function enterCode(prefix: string, code: string): Promise<void> {
  fireEvent.change(await screen.findByTestId(`${prefix}__code`), { target: { value: code } });
  fireEvent.click(screen.getByTestId(`${prefix}__code-submit`));
}

beforeEach(() => {
  push.mockClear();
  login.mockReset();
  login.mockResolvedValue(SIGNED_IN_SESSION);
  repoReset.mockClear();
  repoRedeem.mockClear();
  resetOutcomes.length = 0;
  redeemOutcomes.length = 0;
  window.history.replaceState(null, "", `/reset-password?token=${TOKEN}`);
});

describe("ResetPasswordForm — the second step", () => {
  it("repeats the same token and new password with the code, and keeps the step on a refusal", async () => {
    resetOutcomes.push(
      { kind: ResetPasswordOutcomeKind.SECOND_FACTOR_REQUIRED },
      { kind: ResetPasswordOutcomeKind.SECOND_FACTOR_REFUSED },
      { kind: ResetPasswordOutcomeKind.RESET },
    );
    renderWithIntl(<ResetPasswordForm />);
    fireEvent.change(screen.getByTestId("reset-password-form__password"), {
      target: { value: "a-strong-password" },
    });
    fireEvent.click(screen.getByTestId("reset-password-form__submit"));

    await enterCode("reset-password-form", "000000");
    expect(await screen.findByTestId("reset-password-form__code-refused")).toBeInTheDocument();

    await enterCode("reset-password-form", "123456");
    expect(await screen.findByTestId("reset-password__success")).toBeInTheDocument();
    expect(repoReset).toHaveBeenNthCalledWith(1, {
      token: TOKEN,
      password: "a-strong-password",
      code: undefined,
    });
    expect(repoReset).toHaveBeenNthCalledWith(3, {
      token: TOKEN,
      password: "a-strong-password",
      code: "123456",
    });
  });

  it("goes back to an empty password field", async () => {
    resetOutcomes.push({ kind: ResetPasswordOutcomeKind.SECOND_FACTOR_REQUIRED });
    renderWithIntl(<ResetPasswordForm />);
    fireEvent.change(screen.getByTestId("reset-password-form__password"), {
      target: { value: "a-strong-password" },
    });
    fireEvent.click(screen.getByTestId("reset-password-form__submit"));

    fireEvent.click(await screen.findByTestId("reset-password-form__code-cancel"));

    expect(await screen.findByTestId("reset-password-form__password")).toHaveValue("");
  });
});

describe("RecoveryRedeemForm — the second step", () => {
  it("presents the same secret again with the code and signs in", async () => {
    redeemOutcomes.push(
      { kind: RedeemRecoverySecretOutcomeKind.SECOND_FACTOR_REQUIRED },
      { kind: RedeemRecoverySecretOutcomeKind.REDEEMED },
    );
    renderWithIntl(<RecoveryRedeemForm />);
    fireEvent.change(screen.getByTestId("recovery-redeem-form__secret"), {
      target: { value: SECRET },
    });
    fireEvent.click(screen.getByTestId("recovery-redeem-form__submit"));

    await enterCode("recovery-redeem-form", "7KQ2-M9XH-4TVA");

    await waitFor(() => expect(push).toHaveBeenCalledWith("/backoffice"));
    expect(repoRedeem).toHaveBeenNthCalledWith(1, SECRET, undefined);
    expect(repoRedeem).toHaveBeenNthCalledWith(2, SECRET, "7KQ2-M9XH-4TVA");
  });

  it("says a refused code was refused, not that the secret failed", async () => {
    redeemOutcomes.push({ kind: RedeemRecoverySecretOutcomeKind.SECOND_FACTOR_REQUIRED });
    renderWithIntl(<RecoveryRedeemForm />);
    fireEvent.change(screen.getByTestId("recovery-redeem-form__secret"), {
      target: { value: SECRET },
    });
    fireEvent.click(screen.getByTestId("recovery-redeem-form__submit"));

    await enterCode("recovery-redeem-form", "000000");

    expect(await screen.findByTestId("recovery-redeem-form__code-refused")).toBeInTheDocument();
    expect(screen.queryByTestId("recovery-redeem-form__invalid")).not.toBeInTheDocument();
  });

  it("says to wait when the code budget is spent", async () => {
    redeemOutcomes.push(
      { kind: RedeemRecoverySecretOutcomeKind.SECOND_FACTOR_REQUIRED },
      { kind: RedeemRecoverySecretOutcomeKind.RATE_LIMITED },
    );
    renderWithIntl(<RecoveryRedeemForm />);
    fireEvent.change(screen.getByTestId("recovery-redeem-form__secret"), {
      target: { value: SECRET },
    });
    fireEvent.click(screen.getByTestId("recovery-redeem-form__submit"));

    await enterCode("recovery-redeem-form", "123456");

    expect(
      await screen.findByTestId("recovery-redeem-form__code-rate-limited"),
    ).toBeInTheDocument();
  });
});

describe("ResetPasswordForm — after the second step answers", () => {
  it("says to wait when the code budget is spent", async () => {
    resetOutcomes.push(
      { kind: ResetPasswordOutcomeKind.SECOND_FACTOR_REQUIRED },
      { kind: ResetPasswordOutcomeKind.RATE_LIMITED },
    );
    renderWithIntl(<ResetPasswordForm />);
    fireEvent.change(screen.getByTestId("reset-password-form__password"), {
      target: { value: "a-strong-password" },
    });
    fireEvent.click(screen.getByTestId("reset-password-form__submit"));

    await enterCode("reset-password-form", "123456");

    expect(await screen.findByTestId("reset-password-form__code-rate-limited")).toBeInTheDocument();
    expect(screen.getByTestId("reset-password-form__code")).toHaveValue("");
  });

  it("never posts the spent link again when the probe after the reset fails: it only probes again", async () => {
    resetOutcomes.push(
      { kind: ResetPasswordOutcomeKind.SECOND_FACTOR_REQUIRED },
      { kind: ResetPasswordOutcomeKind.RESET },
    );
    login.mockResolvedValueOnce(null);
    renderWithIntl(<ResetPasswordForm />);
    fireEvent.change(screen.getByTestId("reset-password-form__password"), {
      target: { value: "a-strong-password" },
    });
    fireEvent.click(screen.getByTestId("reset-password-form__submit"));

    await enterCode("reset-password-form", "123456");

    fireEvent.click(await screen.findByTestId("reset-password-form__continue"));
    expect(await screen.findByTestId("reset-password__success")).toBeInTheDocument();
    expect(repoReset).toHaveBeenCalledTimes(2);
  });
});
