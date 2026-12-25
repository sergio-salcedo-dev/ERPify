import { describe, it, expect, beforeEach, vi } from "vitest";
import { screen, fireEvent, waitFor } from "@testing-library/react";
import { renderWithIntl } from "../../../_intl";
import { HttpError } from "@/context/shared/http-client/domain/HttpError";

const changePassword = vi.hoisted(() => vi.fn());
const me = vi.hoisted(() => vi.fn());
vi.mock("@/context/shared/dependency-injection/infrastructure/Container", () => ({
  container: {
    get: () => ({
      changePassword: (...args: unknown[]) => changePassword(...args),
      me: (...args: unknown[]) => me(...args),
    }),
  },
}));

import { ChangePasswordForm } from "@/app/backoffice/profile/_components/ChangePasswordForm";
import { AuthProvider } from "@/context/shared/access/infrastructure/ui/AuthProvider";
import { UserStatus } from "@/context/shared/access/domain/UserStatus";
import type { Identity } from "@/context/shared/access/domain/Identity";

const ME: Identity = {
  id: "0190ffff-aaaa-7bbb-8ccc-0d1e2f3a4b5c",
  email: "me@erpify.test",
  status: UserStatus.ACTIVE,
  roles: ["VIEWER"],
  permissions: [],
};

function refusedCode(): HttpError {
  return new HttpError({
    type: "invalid-second-factor-code",
    title: "The verification code is not valid.",
    status: 403,
    instance: "0190ffff-aaaa-7bbb-8ccc-0d1e2f3a4b5c",
    "correlation-id": "0190ffff-aaaa-7bbb-8ccc-0d1e2f3a4b5d",
  });
}

function fill(): void {
  fireEvent.change(screen.getByTestId("change-password-form__current-password"), {
    target: { value: "old-password" },
  });
  fireEvent.change(screen.getByTestId("change-password-form__new-password"), {
    target: { value: "new-password-1" },
  });
}

function renderForm(identity: Identity): void {
  me.mockResolvedValue(identity);
  renderWithIntl(
    <AuthProvider>
      <ChangePasswordForm />
    </AuthProvider>,
  );
}

describe("ChangePasswordForm — the caller's second factor", () => {
  beforeEach(() => {
    changePassword.mockReset();
    me.mockReset();
  });

  it("asks nothing more of a caller without a factor", async () => {
    changePassword.mockResolvedValue(undefined);
    renderForm({ ...ME, secondFactorEnabled: false });

    await screen.findByTestId("change-password-form__current-password");
    expect(screen.queryByTestId("change-password-form__code")).not.toBeInTheDocument();
    fill();
    fireEvent.click(screen.getByTestId("change-password-form__submit"));

    await waitFor(() =>
      expect(changePassword).toHaveBeenCalledWith({
        currentPassword: "old-password",
        newPassword: "new-password-1",
      }),
    );
  });

  it("asks for the code up front when the session says a factor is on, and sends it", async () => {
    changePassword.mockResolvedValue(undefined);
    renderForm({ ...ME, secondFactorEnabled: true });

    const code = await screen.findByTestId("change-password-form__code");
    fill();
    fireEvent.click(screen.getByTestId("change-password-form__submit"));
    expect(
      await screen.findByText(/Enter the code from your authenticator app/),
    ).toBeInTheDocument();
    expect(changePassword).not.toHaveBeenCalled();

    fireEvent.change(code, { target: { value: "123456" } });
    fireEvent.click(screen.getByTestId("change-password-form__submit"));

    await waitFor(() =>
      expect(changePassword).toHaveBeenCalledWith({
        currentPassword: "old-password",
        newPassword: "new-password-1",
        code: "123456",
      }),
    );
  });

  it("shows a refused code on the code field — appearing it if the session did not know — until the next try", async () => {
    changePassword.mockRejectedValueOnce(refusedCode()).mockResolvedValueOnce(undefined);
    renderForm({ ...ME });

    await screen.findByTestId("change-password-form__current-password");
    fill();
    fireEvent.click(screen.getByTestId("change-password-form__submit"));

    const code = await screen.findByTestId("change-password-form__code");
    expect(await screen.findByText("The verification code is not valid.")).toBeInTheDocument();
    expect(screen.queryByTestId("change-password-form__mutation-error")).not.toBeInTheDocument();

    fireEvent.change(code, { target: { value: "654321" } });
    fireEvent.click(screen.getByTestId("change-password-form__submit"));

    await waitFor(() =>
      expect(changePassword).toHaveBeenLastCalledWith(expect.objectContaining({ code: "654321" })),
    );
    expect(await screen.findByTestId("change-password-form__success")).toBeInTheDocument();
  });
});
