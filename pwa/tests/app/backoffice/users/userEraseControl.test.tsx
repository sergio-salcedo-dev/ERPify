import { describe, it, expect, beforeEach, vi } from "vitest";
import { fireEvent, screen, waitFor } from "@testing-library/react";
import { renderWithIntl } from "../../../_intl";

const eraseRun = vi.hoisted(() => vi.fn());
const me = vi.hoisted(() => vi.fn());
const push = vi.hoisted(() => vi.fn());

// The control resolves its use case from the container; the AuthProvider hydrates the session from `/me`
// through the same container. Dispatch by token so the gate sees a real permission set while the erase path
// hits the mocked use case — never the real Inversify wiring.
vi.mock("@/context/shared/dependency-injection/infrastructure/Container", () => ({
  container: {
    get: (token: string) => {
      if (token === "BackOfficeFulfilIdentityErasure") return { run: eraseRun };
      return { me: (...args: unknown[]) => me(...args) };
    },
  },
}));

vi.mock("@/context/shared/notification/infrastructure/Toast", () => ({
  toastNotifier: {
    success: vi.fn(),
    error: vi.fn(),
    info: vi.fn(),
    warning: vi.fn(),
    dismissAll: vi.fn(),
  },
}));

vi.mock("next/navigation", () => ({
  useRouter: () => ({ push }),
  usePathname: () => "/backoffice/users",
}));

import { toastNotifier } from "@/context/shared/notification/infrastructure/Toast";
import { UserEraseControl } from "@/app/backoffice/users/_components/UserEraseControl";
import { AuthProvider } from "@/context/shared/access/infrastructure/ui/AuthProvider";
import { User } from "@/context/backoffice/user/domain/User";
import { UserStatus } from "@/context/shared/access/domain/UserStatus";
import { Permission } from "@/context/shared/access/domain/Permission";
import { Role } from "@/context/shared/access/domain/Role";
import { HttpError } from "@/context/shared/http-client/domain/HttpError";
import type { Identity } from "@/context/shared/access/domain/Identity";
import type { ProblemDetails } from "@/context/shared/error/domain/ProblemDetails";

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

const VIEWER: Identity = { ...ADMIN, roles: [Role.VIEWER], permissions: [Permission.USERS_READ] };

function user(status: UserStatus = UserStatus.ACTIVE): User {
  return User.fromPrimitives({
    id: TARGET_ID,
    email: TARGET_EMAIL,
    status,
    roles: [Role.VIEWER],
    createdAt: "2026-01-01T00:00:00+00:00",
    updatedAt: "2026-01-02T00:00:00+00:00",
  });
}

function problem(): ProblemDetails {
  return {
    type: "self-erasure-forbidden",
    title: "An administrator cannot erase their own identity.",
    status: 409,
    instance: "0190ffff-aaaa-7bbb-8ccc-0d1e2f3a4b60",
    "correlation-id": "0190ffff-aaaa-7bbb-8ccc-0d1e2f3a4b61",
  };
}

function wrongPassword(): HttpError {
  return new HttpError({
    type: "invalid-current-password",
    title: "The current password is incorrect.",
    status: 403,
    instance: "0190ffff-aaaa-7bbb-8ccc-0d1e2f3a4b62",
    "correlation-id": "0190ffff-aaaa-7bbb-8ccc-0d1e2f3a4b63",
  });
}

/** Retype the email and continue: the first of the two brakes in front of the erasure. */
async function askForProof(): Promise<void> {
  fireEvent.click(await screen.findByTestId("user-erase__trigger"));
  fireEvent.change(await screen.findByTestId("user-erase__confirm-input"), {
    target: { value: TARGET_EMAIL },
  });
  fireEvent.click(screen.getByTestId("user-erase__confirm"));
  await screen.findByTestId("user-erase-proof__password");
}

function proveWith(password: string = PASSWORD): void {
  fireEvent.change(screen.getByTestId("user-erase-proof__password"), {
    target: { value: password },
  });
  fireEvent.click(screen.getByTestId("user-erase-proof__confirm"));
}

async function eraseWith(password?: string): Promise<void> {
  await askForProof();
  proveWith(password);
}

function renderControl(subject: User = user()) {
  return renderWithIntl(
    <AuthProvider>
      <UserEraseControl user={subject} onDone={vi.fn()} />
    </AuthProvider>,
  );
}

describe("UserEraseControl", () => {
  beforeEach(() => {
    vi.clearAllMocks();
    me.mockResolvedValue(ADMIN);
  });

  it("shows the erase control for an admin holding users.erase", async () => {
    renderControl();

    expect(await screen.findByTestId("user-erase")).toBeInTheDocument();
    expect(screen.getByTestId("user-erase__trigger")).toBeInTheDocument();
  });

  it("continues to the password with Enter once the email matches, and not before", async () => {
    renderControl();
    fireEvent.click(await screen.findByTestId("user-erase__trigger"));
    const input = await screen.findByTestId<HTMLInputElement>("user-erase__confirm-input");
    // Enter in a box submits the form it belongs to.
    const pressEnter = (): boolean => fireEvent.submit(input.form as HTMLFormElement);

    fireEvent.change(input, { target: { value: "mallory" } });
    pressEnter();
    expect(screen.queryByTestId("user-erase-proof__password")).toBeNull();

    fireEvent.change(input, { target: { value: TARGET_EMAIL } });
    pressEnter();
    expect(await screen.findByTestId("user-erase-proof__password")).toBeInTheDocument();
    expect(eraseRun).not.toHaveBeenCalled();
  });

  it("accepts the email a phone typed or filled in, with a space after it and nothing capitalised", async () => {
    renderControl();
    fireEvent.click(await screen.findByTestId("user-erase__trigger"));
    const input = await screen.findByTestId("user-erase__confirm-input");
    expect(input).toHaveAttribute("autocapitalize", "none");
    expect(input).toHaveAttribute("spellcheck", "false");

    fireEvent.change(input, { target: { value: `${TARGET_EMAIL} ` } });

    expect(screen.getByTestId("user-erase__confirm")).toBeEnabled();
  });

  it("offers no trigger on the operator's own identity, whatever case the id is spelled in", async () => {
    // The API refuses a self-targeted erasure; a trigger that can only fail is not offered.
    me.mockResolvedValue({ ...ADMIN, id: TARGET_ID.toUpperCase() });
    renderControl();

    expect(await screen.findByTestId("user-erase__self")).toHaveTextContent(
      "You cannot erase your own identity.",
    );
    expect(screen.queryByTestId("user-erase__trigger")).not.toBeInTheDocument();
  });

  it("hides the control when the session lacks users.erase", async () => {
    me.mockResolvedValue(VIEWER);
    renderControl();

    await waitFor(() => expect(me).toHaveBeenCalled());
    expect(screen.queryByTestId("user-erase")).not.toBeInTheDocument();
  });

  it("keeps continue disabled until the email is typed, then asks for the password before erasing", async () => {
    eraseRun.mockResolvedValueOnce(undefined);
    renderControl();

    fireEvent.click(await screen.findByTestId("user-erase__trigger"));

    const confirm = await screen.findByTestId("user-erase__confirm");
    expect(confirm).toBeDisabled();

    fireEvent.change(screen.getByTestId("user-erase__confirm-input"), {
      target: { value: "nope" },
    });
    expect(confirm).toBeDisabled();

    fireEvent.change(screen.getByTestId("user-erase__confirm-input"), {
      target: { value: TARGET_EMAIL },
    });
    expect(confirm).toBeEnabled();

    fireEvent.click(confirm);

    // Continuing sends nothing: the request leaves only once the caller proves their password.
    const password = await screen.findByTestId("user-erase-proof__password");
    expect(eraseRun).not.toHaveBeenCalled();

    fireEvent.change(password, { target: { value: PASSWORD } });
    fireEvent.click(screen.getByTestId("user-erase-proof__confirm"));

    await waitFor(() =>
      expect(eraseRun).toHaveBeenCalledWith(TARGET_ID, { currentPassword: PASSWORD }),
    );
    await waitFor(() => expect(push).toHaveBeenCalled());
  });

  it("says of a pending row that only the invitation goes, in every step", async () => {
    eraseRun.mockResolvedValueOnce(undefined);
    renderControl(user(UserStatus.INVITED));

    expect(await screen.findByTestId("user-erase")).toHaveTextContent("It erases no account");
    await askForProof();
    expect(screen.getByRole("dialog")).toHaveTextContent(
      "Enter your password to permanently erase the invitation sent to mallory@erpify.test. This cannot be undone.",
    );
    proveWith();
    await waitFor(() => expect(push).toHaveBeenCalled());
    expect(toastNotifier.success).toHaveBeenCalledWith("Invitation erased", {
      description: TARGET_EMAIL,
    });
  });

  it("asks about the invitation and not about an identity", async () => {
    renderControl(user(UserStatus.INVITED));
    fireEvent.click(await screen.findByTestId("user-erase__trigger"));

    const dialog = await screen.findByRole("dialog", { name: "Erase this invitation" });
    expect(dialog).toHaveTextContent("It erases no account");
    expect(dialog).not.toHaveTextContent("audit record");
  });

  it("answers a wrong password on its field, erases nothing and lets the next try through", async () => {
    eraseRun.mockRejectedValueOnce(wrongPassword()).mockResolvedValueOnce(undefined);
    renderControl();

    await eraseWith("wrongPassword1");

    expect(await screen.findByText("The current password is incorrect.")).toBeInTheDocument();
    expect(push).not.toHaveBeenCalled();
    expect(screen.queryByTestId("user-erase__error")).not.toBeInTheDocument();

    fireEvent.change(screen.getByTestId("user-erase-proof__password"), {
      target: { value: PASSWORD },
    });
    fireEvent.click(screen.getByTestId("user-erase-proof__confirm"));

    await waitFor(() =>
      expect(eraseRun).toHaveBeenLastCalledWith(TARGET_ID, { currentPassword: PASSWORD }),
    );
    await waitFor(() => expect(push).toHaveBeenCalled());
  });

  it("surfaces a server problem in the persistent error surface and does not navigate", async () => {
    eraseRun.mockRejectedValueOnce(new HttpError(problem()));
    renderControl();

    await eraseWith();

    expect(await screen.findByTestId("user-erase__error")).toBeInTheDocument();
    expect(push).not.toHaveBeenCalled();
  });

  it("dismisses the persistent error surface", async () => {
    eraseRun.mockRejectedValueOnce(new HttpError(problem()));
    renderControl();

    await eraseWith();

    fireEvent.click(await screen.findByTestId("user-erase__error__dismiss"));

    await waitFor(() => expect(screen.queryByTestId("user-erase__error")).not.toBeInTheDocument());
  });

  it("forgets the retyped email when the password step is cancelled, so the first brake applies again", async () => {
    renderControl();

    fireEvent.click(await screen.findByTestId("user-erase__trigger"));
    fireEvent.change(await screen.findByTestId("user-erase__confirm-input"), {
      target: { value: TARGET_EMAIL },
    });
    fireEvent.click(screen.getByTestId("user-erase__confirm"));

    fireEvent.click(await screen.findByTestId("user-erase-proof__cancel"));
    expect(eraseRun).not.toHaveBeenCalled();

    fireEvent.click(await screen.findByTestId("user-erase__trigger"));
    expect(await screen.findByTestId("user-erase__confirm")).toBeDisabled();
    expect(screen.getByTestId("user-erase__confirm-input")).toHaveValue("");
  });

  it("resets the typed confirmation when the dialog is cancelled", async () => {
    renderControl();

    fireEvent.click(await screen.findByTestId("user-erase__trigger"));
    fireEvent.change(await screen.findByTestId("user-erase__confirm-input"), {
      target: { value: TARGET_EMAIL },
    });
    expect(screen.getByTestId("user-erase__confirm")).toBeEnabled();

    fireEvent.click(screen.getByTestId("user-erase__cancel"));

    // Re-opening shows an empty, disabled confirm — the typed phrase was cleared on close.
    fireEvent.click(await screen.findByTestId("user-erase__trigger"));
    expect(await screen.findByTestId("user-erase__confirm")).toBeDisabled();
  });
});
