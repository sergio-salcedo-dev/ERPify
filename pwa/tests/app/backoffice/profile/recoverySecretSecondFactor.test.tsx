import { answeredInSpanish } from "../../../_answeredInSpanish";
import { beforeEach, describe, expect, it, vi } from "vitest";
import { fireEvent, screen, waitFor } from "@testing-library/react";
import { renderWithIntl } from "../../../_intl";
import { HttpError } from "@/context/shared/http-client/domain/HttpError";

const read = vi.fn();
const mint = vi.fn();
const revoke = vi.fn();
vi.mock("@/context/shared/dependency-injection/infrastructure/Container", () => ({
  container: {
    get: () => ({
      read: (...args: unknown[]) => read(...args),
      mint: (...args: unknown[]) => mint(...args),
      revoke: (...args: unknown[]) => revoke(...args),
    }),
  },
}));

import { MintRecoverySecretForm } from "@/app/backoffice/profile/_components/MintRecoverySecretForm";
import { RecoverySecretPanel } from "@/app/backoffice/profile/_components/RecoverySecretPanel";

const PASSWORD = "correct-horse-battery";
const MINTED = {
  secret: "sel.ver",
  mintedAt: "2026-08-01T09:00:00.000Z",
  expiresAt: "2036-08-01T09:00:00.000Z",
};

function refusal(type: string, title: string): HttpError {
  return new HttpError({
    type,
    title,
    status: 403,
    instance: "0190ffff-aaaa-7bbb-8ccc-0d1e2f3a4b5c",
    "correlation-id": "0190ffff-aaaa-7bbb-8ccc-0d1e2f3a4b5d",
  });
}

beforeEach(() => {
  read.mockReset();
  mint.mockReset();
  revoke.mockReset();
});

describe("MintRecoverySecretForm — the caller's second factor", () => {
  it("shows the code field on the server's demand, keeps the refusal there, and sends the code next", async () => {
    mint
      .mockRejectedValueOnce(
        answeredInSpanish(
          refusal("invalid-second-factor-code", "The verification code is not valid."),
        ),
      )
      .mockResolvedValueOnce(MINTED);
    const onMinted = vi.fn();
    renderWithIntl(<MintRecoverySecretForm onMinted={onMinted} onProblem={vi.fn()} />);

    fireEvent.change(screen.getByTestId("mint-recovery-secret__current-password"), {
      target: { value: PASSWORD },
    });
    await waitFor(() =>
      expect(screen.getByTestId("mint-recovery-secret__submit")).not.toBeDisabled(),
    );
    fireEvent.click(screen.getByTestId("mint-recovery-secret__submit"));

    const code = await screen.findByTestId("mint-recovery-secret__code");
    expect(await screen.findByText("The verification code is not valid.")).toHaveAttribute(
      "lang",
      "es",
    );
    await waitFor(() => expect(code).toHaveFocus());

    fireEvent.change(code, { target: { value: "123456" } });
    fireEvent.click(screen.getByTestId("mint-recovery-secret__submit"));

    await waitFor(() => expect(onMinted).toHaveBeenCalledWith(MINTED));
    expect(mint).toHaveBeenLastCalledWith({ currentPassword: PASSWORD, code: "123456" });
  });

  it("empties a sent code when the password was wrong and asks for a new one", async () => {
    mint
      .mockRejectedValueOnce(
        refusal("invalid-second-factor-code", "The verification code is not valid."),
      )
      .mockRejectedValueOnce(
        refusal("invalid-current-password", "The current password is incorrect."),
      );
    renderWithIntl(<MintRecoverySecretForm onMinted={vi.fn()} onProblem={vi.fn()} />);
    fireEvent.change(screen.getByTestId("mint-recovery-secret__current-password"), {
      target: { value: PASSWORD },
    });
    await waitFor(() =>
      expect(screen.getByTestId("mint-recovery-secret__submit")).not.toBeDisabled(),
    );
    fireEvent.click(screen.getByTestId("mint-recovery-secret__submit"));
    const code = await screen.findByTestId("mint-recovery-secret__code");

    fireEvent.change(code, { target: { value: "123456" } });
    fireEvent.click(screen.getByTestId("mint-recovery-secret__submit"));

    expect(
      await screen.findByText(/Enter a new code from your authenticator app/),
    ).toBeInTheDocument();
    expect(code).toHaveValue("");
  });
});

describe("<RecoverySecretPanel> — revoking with the caller's second factor", () => {
  it("asks for the code from the next opening once a revoke was refused for it, and sends it", async () => {
    read.mockResolvedValue({
      exists: true,
      live: true,
      mintedAt: MINTED.mintedAt,
      expiresAt: MINTED.expiresAt,
    });
    revoke
      .mockRejectedValueOnce(
        refusal("invalid-second-factor-code", "The verification code is not valid."),
      )
      .mockResolvedValueOnce(undefined);
    renderWithIntl(<RecoverySecretPanel />);

    fireEvent.click(await screen.findByTestId("recovery-secret__revoke"));
    fireEvent.change(await screen.findByTestId("recovery-secret__revoke-password"), {
      target: { value: PASSWORD },
    });
    expect(screen.queryByTestId("recovery-secret__revoke-code")).not.toBeInTheDocument();
    fireEvent.click(screen.getByTestId("recovery-secret__revoke-confirm"));

    // The refusal stays on the panel's persistent banner; the dialog closed and forgot what was typed.
    expect(await screen.findByTestId("recovery-secret__revoke-error")).toHaveTextContent(
      "invalid-second-factor-code",
    );
    await waitFor(() =>
      expect(screen.queryByTestId("recovery-secret__revoke-dialog")).not.toBeInTheDocument(),
    );

    fireEvent.click(screen.getByTestId("recovery-secret__revoke"));
    fireEvent.change(await screen.findByTestId("recovery-secret__revoke-password"), {
      target: { value: PASSWORD },
    });
    fireEvent.change(screen.getByTestId("recovery-secret__revoke-code"), {
      target: { value: "123456" },
    });
    fireEvent.click(screen.getByTestId("recovery-secret__revoke-confirm"));

    await waitFor(() =>
      expect(revoke).toHaveBeenLastCalledWith({ currentPassword: PASSWORD, code: "123456" }),
    );
  });
});
