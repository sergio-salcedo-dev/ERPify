import { answeredInSpanish } from "../../../_answeredInSpanish";
import { beforeEach, describe, expect, it, vi } from "vitest";
import { fireEvent, screen, waitFor } from "@testing-library/react";
import { renderWithIntl } from "../../../_intl";

const mocks = vi.hoisted(() => ({ inviteRun: vi.fn(), me: vi.fn() }));

vi.mock("next/navigation", () => ({
  useRouter: () => ({ push: vi.fn(), refresh: vi.fn(), back: vi.fn() }),
  usePathname: () => "/backoffice/users/invite",
}));
vi.mock("@/context/shared/dependency-injection/infrastructure/Container", () => ({
  container: {
    get: (token: string) => {
      if (token === "BackOfficeInviteUser") return { run: mocks.inviteRun };
      if (token === "IdentityRepository") return { me: (...args: unknown[]) => mocks.me(...args) };
      if (token === "SessionsRepository") return { revokeCurrent: vi.fn() };
      throw new Error(`Unexpected DI token ${token}`);
    },
  },
}));
vi.mock("@/context/shared/notification/infrastructure/Toast", () => ({
  toastNotifier: { success: vi.fn(), error: vi.fn(), info: vi.fn(), warning: vi.fn() },
}));

import { InviteUserForm } from "@/app/backoffice/users/_components/InviteUserForm";
import { AuthProvider } from "@/context/shared/access/infrastructure/ui/AuthProvider";
import { Permission } from "@/context/shared/access/domain/Permission";
import { Role } from "@/context/shared/access/domain/Role";
import { UserStatus } from "@/context/shared/access/domain/UserStatus";
import { HttpError } from "@/context/shared/http-client/domain/HttpError";
import type { Identity } from "@/context/shared/access/domain/Identity";

const GRANTER: Identity = {
  id: "0190ffff-aaaa-7bbb-8ccc-0d1e2f3a4b5c",
  email: "granter@erpify.test",
  status: UserStatus.ACTIVE,
  roles: [Role.ADMIN],
  permissions: [Permission.USERS_INVITE, Permission.USERS_GRANT_ADMIN],
};
const PASSWORD = "inviterPassword1";

function refusal(type: string, status: number, title: string): HttpError {
  return new HttpError({
    type,
    title,
    status,
    instance: "0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5b",
    "correlation-id": "0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a6c",
  });
}

async function fillAdminInvitation(): Promise<void> {
  fireEvent.change(await screen.findByTestId("invite-user-form__email"), {
    target: { value: "newadmin@erpify.test" },
  });
  fireEvent.click(await screen.findByTestId(`invite-user-form__role-${Role.ADMIN}`));
  fireEvent.change(screen.getByTestId("invite-user-form__current-password"), {
    target: { value: PASSWORD },
  });
}

function renderForm(identity: Identity): void {
  mocks.me.mockResolvedValue(identity);
  renderWithIntl(
    <AuthProvider>
      <InviteUserForm />
    </AuthProvider>,
  );
}

describe("InviteUserForm — the inviter's second factor on an ADMIN grant", () => {
  beforeEach(() => vi.clearAllMocks());

  it("asks for the inviter's code beside the password, and sends it", async () => {
    mocks.inviteRun.mockResolvedValue(undefined);
    renderForm({ ...GRANTER, secondFactorEnabled: true });

    await fillAdminInvitation();
    fireEvent.change(screen.getByTestId("invite-user-form__code"), { target: { value: "123456" } });
    fireEvent.click(screen.getByTestId("invite-user-form__submit"));

    await waitFor(() =>
      expect(mocks.inviteRun).toHaveBeenCalledWith({
        email: "newadmin@erpify.test",
        roles: [Role.ADMIN],
        currentPassword: PASSWORD,
        code: "123456",
      }),
    );
  });

  it("asks for no code on an invitation that grants no ADMIN", async () => {
    renderForm({ ...GRANTER, secondFactorEnabled: true });

    fireEvent.change(await screen.findByTestId("invite-user-form__email"), {
      target: { value: "editor@erpify.test" },
    });
    fireEvent.click(screen.getByTestId(`invite-user-form__role-${Role.EDITOR}`));

    expect(screen.queryByTestId("invite-user-form__code")).not.toBeInTheDocument();
  });

  it("shows the code field when the server demands one, keeps the refusal on it and empties it", async () => {
    mocks.inviteRun
      .mockRejectedValueOnce(
        answeredInSpanish(
          refusal("invalid-second-factor-code", 403, "The verification code is not valid."),
        ),
      )
      .mockResolvedValueOnce(undefined);
    renderForm(GRANTER);

    await fillAdminInvitation();
    expect(screen.queryByTestId("invite-user-form__code")).not.toBeInTheDocument();
    fireEvent.click(screen.getByTestId("invite-user-form__submit"));

    const code = await screen.findByTestId("invite-user-form__code");
    expect(await screen.findByText("The verification code is not valid.")).toHaveAttribute(
      "lang",
      "es",
    );
    await waitFor(() => expect(code).toHaveFocus());

    fireEvent.change(code, { target: { value: "654321" } });
    fireEvent.click(screen.getByTestId("invite-user-form__submit"));
    await waitFor(() =>
      expect(mocks.inviteRun).toHaveBeenLastCalledWith(expect.objectContaining({ code: "654321" })),
    );
  });

  it("empties a sent code when the password was wrong, and asks for a new one", async () => {
    mocks.inviteRun.mockRejectedValueOnce(
      refusal("invalid-current-password", 403, "The current password is incorrect."),
    );
    renderForm({ ...GRANTER, secondFactorEnabled: true });

    await fillAdminInvitation();
    fireEvent.change(screen.getByTestId("invite-user-form__code"), { target: { value: "123456" } });
    fireEvent.click(screen.getByTestId("invite-user-form__submit"));

    expect(
      await screen.findByText(/Enter a new code from your authenticator app/),
    ).toBeInTheDocument();
    expect(screen.getByTestId("invite-user-form__code")).toHaveValue("");
  });
});
