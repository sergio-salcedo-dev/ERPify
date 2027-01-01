import { describe, it, expect, beforeEach, vi } from "vitest";
import { fireEvent, screen, waitFor } from "@testing-library/react";
import { Locale } from "@/context/shared/i18n/domain/Locale";
import { renderWithIntl } from "../../../_intl";

const removeRun = vi.hoisted(() => vi.fn());
const me = vi.hoisted(() => vi.fn());
const push = vi.hoisted(() => vi.fn());
const success = vi.hoisted(() => vi.fn());

vi.mock("@/context/shared/dependency-injection/infrastructure/Container", () => ({
  container: {
    get: (token: string) =>
      token === "BackOfficeRemoveUserFromOrganization"
        ? { run: removeRun }
        : { me: (...args: unknown[]) => me(...args) },
  },
}));

vi.mock("@/context/shared/notification/infrastructure/Toast", () => ({
  toastNotifier: { success, error: vi.fn(), info: vi.fn(), warning: vi.fn(), dismissAll: vi.fn() },
}));

vi.mock("next/navigation", () => ({
  useRouter: () => ({ push }),
  usePathname: () => "/backoffice/users",
}));

import { UserRemoveControl } from "@/app/backoffice/users/_components/UserRemoveControl";
import { AuthProvider } from "@/context/shared/access/infrastructure/ui/AuthProvider";
import { User } from "@/context/backoffice/user/domain/User";
import { UserStatus } from "@/context/shared/access/domain/UserStatus";
import { Permission } from "@/context/shared/access/domain/Permission";
import { Role } from "@/context/shared/access/domain/Role";
import { HttpError } from "@/context/shared/http-client/domain/HttpError";
import type { Identity } from "@/context/shared/access/domain/Identity";

const TARGET_ID = "0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5c";
const TARGET_EMAIL = "mallory@erpify.test";
const PASSWORD = "callerPassword1";

const ADMIN: Identity = {
  id: "0190ffff-aaaa-7bbb-8ccc-0d1e2f3a4b5c",
  email: "admin@erpify.test",
  status: UserStatus.ACTIVE,
  roles: [Role.ADMIN],
  permissions: [Permission.USERS_READ, Permission.USERS_ERASE],
};

function renderControl(locale: Locale = Locale.EN, status: UserStatus = UserStatus.ACTIVE) {
  return renderWithIntl(
    <AuthProvider>
      <UserRemoveControl
        onDone={vi.fn()}
        user={User.fromPrimitives({
          id: TARGET_ID,
          email: TARGET_EMAIL,
          status,
          roles: [Role.VIEWER],
          createdAt: "2026-01-01T00:00:00+00:00",
          updatedAt: "2026-01-02T00:00:00+00:00",
        })}
      />
    </AuthProvider>,
    locale,
  );
}

/** Retype the email, continue, and submit the password step: the two brakes in front of the act. */
async function remove(): Promise<void> {
  fireEvent.click(await screen.findByTestId("user-remove__trigger"));
  const confirm = await screen.findByTestId("user-remove__confirm");
  expect(confirm).toBeDisabled();
  fireEvent.change(screen.getByTestId("user-remove__confirm-input"), {
    target: { value: TARGET_EMAIL },
  });
  fireEvent.click(confirm);
  expect(removeRun).not.toHaveBeenCalled();
  fireEvent.change(await screen.findByTestId("user-remove-proof__password"), {
    target: { value: PASSWORD },
  });
  fireEvent.click(screen.getByTestId("user-remove-proof__confirm"));
}

describe("UserRemoveControl", () => {
  beforeEach(() => {
    vi.clearAllMocks();
    me.mockResolvedValue(ADMIN);
  });

  it("is not offered on a pending row, which nobody has joined with", async () => {
    renderControl(Locale.EN, UserStatus.INVITED);
    await waitFor(() => expect(me).toHaveBeenCalled());
    // The session is in place once a turn has passed, which is when the control of a member would show.
    await new Promise((resolve) => setTimeout(resolve, 0));

    expect(screen.queryByTestId("user-remove")).not.toBeInTheDocument();
  });

  it("removes behind both brakes and never says whether the account went", async () => {
    removeRun.mockResolvedValueOnce(undefined);
    renderControl();

    await remove();

    await waitFor(() =>
      expect(removeRun).toHaveBeenCalledWith(TARGET_ID, { currentPassword: PASSWORD }),
    );
    await waitFor(() => expect(push).toHaveBeenCalledWith("/backoffice/users"));
    expect(success).toHaveBeenCalledWith("User removed from the organization", {
      description: TARGET_EMAIL,
    });
  });

  it.each([
    [
      Locale.EN,
      [
        "If they work in another organization, what they have there and their sign-in stay as they are.",
        "If they work in no other organization, their account is erased and cannot be recovered.",
      ],
    ],
    [
      Locale.ES,
      [
        "Si trabaja en otra organización, lo que tiene allí y su inicio de sesión siguen igual.",
        "Si no trabaja en ninguna otra organización, su cuenta se suprime y no se puede recuperar.",
      ],
    ],
  ])("says in %s what stays, and the rule of what is erased", async (locale, sentences) => {
    renderControl(locale);

    fireEvent.click(await screen.findByTestId("user-remove__trigger"));

    const dialog = await screen.findByTestId("user-remove__dialog");
    for (const sentence of sentences) expect(dialog).toHaveTextContent(sentence);
  });

  it("shows a refusal where it stays, and stays on the page", async () => {
    removeRun.mockRejectedValueOnce(
      new HttpError({
        type: "administrator-removal-requires-demotion",
        title: "Cannot remove somebody who holds the administrator role; remove the role first.",
        status: 409,
        instance: "0190ffff-aaaa-7bbb-8ccc-0d1e2f3a4b60",
        "correlation-id": "0190ffff-aaaa-7bbb-8ccc-0d1e2f3a4b61",
      }),
    );
    renderControl();

    await remove();

    expect(await screen.findByTestId("user-remove__error")).toHaveTextContent(
      "remove the role first",
    );
    expect(push).not.toHaveBeenCalled();
  });

  it("offers nothing on oneself, and nothing at all without the permission", async () => {
    me.mockResolvedValue({ ...ADMIN, id: TARGET_ID.toUpperCase() });
    const own = renderControl();
    expect(await screen.findByTestId("user-remove__self")).toHaveTextContent(
      "You cannot remove yourself",
    );
    expect(screen.queryByTestId("user-remove__trigger")).not.toBeInTheDocument();
    own.unmount();

    me.mockResolvedValue({ ...ADMIN, permissions: [Permission.USERS_READ] });
    renderControl();
    await waitFor(() => expect(me).toHaveBeenCalledTimes(2));
    expect(screen.queryByTestId("user-remove")).not.toBeInTheDocument();
  });
});
