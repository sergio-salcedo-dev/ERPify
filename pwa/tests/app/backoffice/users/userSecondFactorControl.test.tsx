import { describe, it, expect, beforeEach, vi } from "vitest";
import { fireEvent, screen, waitFor } from "@testing-library/react";
import { renderWithIntl } from "../../../_intl";
import { UNKNOWN_OUTCOMES } from "../../../_unknownOutcomes";

const resetRun = vi.hoisted(() => vi.fn());
const me = vi.hoisted(() => vi.fn());

vi.mock("@/context/shared/dependency-injection/infrastructure/Container", () => ({
  container: {
    get: (token: string) => {
      if (token === "BackOfficeResetUserSecondFactor") return { run: resetRun };
      return { me: (...args: unknown[]) => me(...args) };
    },
  },
}));

vi.mock("@/context/shared/notification/infrastructure/Toast", () => ({
  toastNotifier: { success: vi.fn(), error: vi.fn(), info: vi.fn(), warning: vi.fn() },
}));

import { UserSecondFactorControl } from "@/app/backoffice/users/_components/UserSecondFactorControl";
import { AuthProvider } from "@/context/shared/access/infrastructure/ui/AuthProvider";
import { User } from "@/context/backoffice/user/domain/User";
import { UserStatus } from "@/context/shared/access/domain/UserStatus";
import { Permission } from "@/context/shared/access/domain/Permission";
import { Role } from "@/context/shared/access/domain/Role";
import { HttpError } from "@/context/shared/http-client/domain/HttpError";
import { toastNotifier } from "@/context/shared/notification/infrastructure/Toast";
import type { Identity } from "@/context/shared/access/domain/Identity";

const TARGET_ID = "0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5c";
const PASSWORD = "callerPassword1";

const ADMIN: Identity = {
  id: "0190ffff-aaaa-7bbb-8ccc-0d1e2f3a4b5c",
  email: "admin@erpify.test",
  status: UserStatus.ACTIVE,
  roles: [Role.ADMIN],
  permissions: [Permission.USERS_READ, Permission.USERS_RESET_SECOND_FACTOR],
};

function target(flags: { enabled: boolean; locked?: boolean }): User {
  return User.fromPrimitives({
    id: TARGET_ID,
    email: "mallory@erpify.test",
    status: UserStatus.ACTIVE,
    roles: [Role.VIEWER],
    createdAt: "2026-01-01T00:00:00+00:00",
    updatedAt: "2026-01-02T00:00:00+00:00",
    secondFactorEnabled: flags.enabled,
    secondFactorLocked: flags.locked ?? false,
  });
}

function refusal(type: string, status: number): HttpError {
  return new HttpError({
    type,
    title: type,
    status,
    instance: "0190ffff-aaaa-7bbb-8ccc-0d1e2f3a4b60",
    "correlation-id": "0190ffff-aaaa-7bbb-8ccc-0d1e2f3a4b61",
  });
}

function renderControl(user: User, onChanged = vi.fn()) {
  renderWithIntl(
    <AuthProvider>
      <UserSecondFactorControl user={user} onChanged={onChanged} />
    </AuthProvider>,
  );
  return onChanged;
}

async function openAndType(): Promise<void> {
  fireEvent.click(await screen.findByTestId("user-second-factor__reset"));
  fireEvent.change(await screen.findByTestId("user-second-factor-proof__password"), {
    target: { value: PASSWORD },
  });
}

describe("UserSecondFactorControl", () => {
  beforeEach(() => {
    vi.clearAllMocks();
    me.mockResolvedValue(ADMIN);
  });

  it("offers nothing for a user without an enabled factor", async () => {
    renderWithIntl(
      <AuthProvider>
        <UserSecondFactorControl user={target({ enabled: false })} onChanged={vi.fn()} />
        <span data-testid="probe">ready</span>
      </AuthProvider>,
    );

    await screen.findByTestId("probe");
    expect(screen.queryByTestId("user-second-factor")).not.toBeInTheDocument();
  });

  it("offers no reset on the operator's own identity", async () => {
    me.mockResolvedValue({ ...ADMIN, id: TARGET_ID });
    renderControl(target({ enabled: true }));

    expect(await screen.findByTestId("user-second-factor__self")).toBeInTheDocument();
    expect(screen.queryByTestId("user-second-factor__reset")).not.toBeInTheDocument();
  });

  it("resets with the caller's password, sends no lock confirmation and re-reads the detail", async () => {
    resetRun.mockResolvedValueOnce(undefined);
    const onChanged = renderControl(target({ enabled: true }));

    await openAndType();
    fireEvent.click(screen.getByTestId("user-second-factor-proof__confirm"));

    await waitFor(() =>
      expect(resetRun).toHaveBeenCalledWith(TARGET_ID, {
        proof: { currentPassword: PASSWORD },
        confirmLockedFactor: false,
      }),
    );
    await waitFor(() => expect(onChanged).toHaveBeenCalled());
  });

  it("states a lock, and resets it only behind the explicit confirmation", async () => {
    resetRun.mockResolvedValueOnce(undefined);
    renderControl(target({ enabled: true, locked: true }));

    expect(await screen.findByTestId("user-second-factor__locked")).toBeInTheDocument();
    expect(screen.getByTestId("user-second-factor__reset")).toBeDisabled();
    const acknowledge = screen.getByTestId<HTMLInputElement>("user-second-factor__confirm-locked");
    expect(acknowledge.labels?.[0]).toHaveClass("any-pointer-coarse:min-h-11");

    fireEvent.click(acknowledge);
    await openAndType();
    fireEvent.click(screen.getByTestId("user-second-factor-proof__confirm"));

    await waitFor(() =>
      expect(resetRun).toHaveBeenCalledWith(TARGET_ID, {
        proof: { currentPassword: PASSWORD },
        confirmLockedFactor: true,
      }),
    );
  });

  it.each(UNKNOWN_OUTCOMES)(
    "after a %s, says that nobody knows whether the factor was reset and offers to read the user again",
    async (_case, failure) => {
      resetRun.mockRejectedValueOnce(new HttpError(failure));
      const onChanged = renderControl(target({ enabled: true }));

      await openAndType();
      fireEvent.click(screen.getByTestId("user-second-factor-proof__confirm"));

      const surface = await screen.findByTestId("user-second-factor__error");
      expect(surface).toHaveTextContent("It is not known whether the second factor was reset");
      expect(toastNotifier.error).toHaveBeenCalledWith(
        "It is not known whether the second factor was reset",
      );
      expect(onChanged).not.toHaveBeenCalled();
      fireEvent.click(screen.getByTestId("user-second-factor__reload"));
      expect(onChanged).toHaveBeenCalledOnce();
    },
  );

  it("keeps a lock the detail did not know about on the banner and asks for the confirmation", async () => {
    resetRun.mockRejectedValueOnce(refusal("second-factor-locked-confirmation-required", 409));
    const onChanged = renderControl(target({ enabled: true }));

    await openAndType();
    fireEvent.click(screen.getByTestId("user-second-factor-proof__confirm"));

    expect(await screen.findByTestId("user-second-factor__error")).toHaveTextContent(
      "second-factor-locked-confirmation-required",
    );
    expect(screen.getByTestId("user-second-factor__locked")).toBeInTheDocument();
    expect(screen.getByTestId("user-second-factor__reset")).toBeDisabled();
    // Re-reading the detail would unmount the banner; the control states the lock itself.
    expect(onChanged).not.toHaveBeenCalled();
  });

  it("believes a new read of the user over the lock it was told about", async () => {
    resetRun.mockRejectedValueOnce(refusal("second-factor-locked-confirmation-required", 409));
    const control = (user: User) => (
      <AuthProvider>
        <UserSecondFactorControl user={user} onChanged={vi.fn()} />
      </AuthProvider>
    );
    const { rerender } = renderWithIntl(control(target({ enabled: true })));
    await openAndType();
    fireEvent.click(screen.getByTestId("user-second-factor-proof__confirm"));
    fireEvent.click(await screen.findByTestId("user-second-factor__confirm-locked"));

    rerender(control(target({ enabled: true })));

    expect(screen.queryByTestId("user-second-factor__locked")).toBeNull();
    expect(screen.queryByTestId("user-second-factor__error")).toBeNull();

    // What was acknowledged was that lock, not the next one.
    rerender(control(target({ enabled: true, locked: true })));
    expect(screen.getByTestId("user-second-factor__confirm-locked")).not.toBeChecked();
    fireEvent.click(screen.getByTestId("user-second-factor__confirm-locked"));
    rerender(control(target({ enabled: true, locked: true })));
    expect(screen.getByTestId("user-second-factor__confirm-locked")).toBeChecked();
  });

  it("asks the caller for their own code, and keeps a refused one on its field", async () => {
    me.mockResolvedValue({ ...ADMIN, secondFactorEnabled: true });
    resetRun
      .mockRejectedValueOnce(refusal("invalid-second-factor-code", 403))
      .mockResolvedValueOnce(undefined);
    renderControl(target({ enabled: true }));

    await openAndType();
    fireEvent.change(await screen.findByTestId("user-second-factor-proof__code"), {
      target: { value: "000000" },
    });
    fireEvent.click(screen.getByTestId("user-second-factor-proof__confirm"));

    await waitFor(() => expect(resetRun).toHaveBeenCalledTimes(1));
    expect(await screen.findByText("invalid-second-factor-code")).toBeInTheDocument();
    expect(screen.getByTestId("user-second-factor-proof__dialog")).toBeInTheDocument();

    fireEvent.change(screen.getByTestId("user-second-factor-proof__code"), {
      target: { value: "123456" },
    });
    fireEvent.click(screen.getByTestId("user-second-factor-proof__confirm"));

    await waitFor(() =>
      expect(resetRun).toHaveBeenLastCalledWith(TARGET_ID, {
        proof: { currentPassword: PASSWORD, code: "123456" },
        confirmLockedFactor: false,
      }),
    );
  });

  it("refuses to send without the caller's code once the caller holds a factor", async () => {
    me.mockResolvedValue({ ...ADMIN, secondFactorEnabled: true });
    renderControl(target({ enabled: true }));

    await openAndType();
    fireEvent.click(await screen.findByTestId("user-second-factor-proof__confirm"));

    expect(
      await screen.findByText(/Enter the code from your authenticator app/),
    ).toBeInTheDocument();
    expect(resetRun).not.toHaveBeenCalled();
  });

  it("offers a reload when the factor is already gone", async () => {
    resetRun.mockRejectedValueOnce(refusal("second-factor-not-enrolled", 409));
    const onChanged = renderControl(target({ enabled: true }));

    await openAndType();
    fireEvent.click(screen.getByTestId("user-second-factor-proof__confirm"));

    fireEvent.click(await screen.findByTestId("user-second-factor__reload"));
    expect(onChanged).toHaveBeenCalled();
  });

  it("resubmits a lock it was told about with the explicit confirmation, once it is ticked", async () => {
    resetRun
      .mockRejectedValueOnce(refusal("second-factor-locked-confirmation-required", 409))
      .mockResolvedValueOnce(undefined);
    renderControl(target({ enabled: true }));

    await openAndType();
    fireEvent.click(screen.getByTestId("user-second-factor-proof__confirm"));
    await screen.findByTestId("user-second-factor__locked");

    fireEvent.click(screen.getByTestId("user-second-factor__confirm-locked"));
    await openAndType();
    fireEvent.click(screen.getByTestId("user-second-factor-proof__confirm"));

    await waitFor(() =>
      expect(resetRun).toHaveBeenLastCalledWith(TARGET_ID, {
        proof: { currentPassword: PASSWORD },
        confirmLockedFactor: true,
      }),
    );
  });

  it("is hidden from a session without users.resetSecondFactor", async () => {
    me.mockResolvedValue({ ...ADMIN, permissions: [Permission.USERS_READ] });
    renderWithIntl(
      <AuthProvider>
        <UserSecondFactorControl user={target({ enabled: true })} onChanged={vi.fn()} />
        <span data-testid="probe">ready</span>
      </AuthProvider>,
    );

    await screen.findByTestId("probe");
    await waitFor(() => expect(me).toHaveBeenCalled());
    expect(screen.queryByTestId("user-second-factor")).not.toBeInTheDocument();
    expect(screen.queryByTestId("user-second-factor__reset")).not.toBeInTheDocument();
  });

  it("empties the caller's code when the password was wrong, and asks for a new one", async () => {
    me.mockResolvedValue({ ...ADMIN, secondFactorEnabled: true });
    resetRun.mockRejectedValueOnce(refusal("invalid-current-password", 403));
    renderControl(target({ enabled: true }));

    await openAndType();
    fireEvent.change(await screen.findByTestId("user-second-factor-proof__code"), {
      target: { value: "123456" },
    });
    fireEvent.click(screen.getByTestId("user-second-factor-proof__confirm"));

    expect(
      await screen.findByText(/Enter a new code from your authenticator app/),
    ).toBeInTheDocument();
    expect(screen.getByTestId("user-second-factor-proof__code")).toHaveValue("");
    expect(screen.getByText("invalid-current-password")).toBeInTheDocument();
  });

  it("moves the focus to the code field when the server demands one the dialog did not show", async () => {
    resetRun.mockRejectedValueOnce(refusal("invalid-second-factor-code", 403));
    renderControl(target({ enabled: true }));

    await openAndType();
    fireEvent.click(screen.getByTestId("user-second-factor-proof__confirm"));

    const code = await screen.findByTestId("user-second-factor-proof__code");
    await waitFor(() => expect(code).toHaveFocus());
  });
});
