import { answeredInSpanish } from "../../../_answeredInSpanish";
import { beforeEach, describe, expect, it, vi } from "vitest";
import { fireEvent, screen, waitFor } from "@testing-library/react";
import { renderWithIntl } from "../../../_intl";
import { UNKNOWN_OUTCOMES } from "../../../_unknownOutcomes";

const mocks = vi.hoisted(() => ({
  inviteRun: vi.fn(),
  push: vi.fn(),
  refresh: vi.fn(),
  me: vi.fn(),
}));

vi.mock("next/navigation", () => ({
  useRouter: () => ({ push: mocks.push, refresh: mocks.refresh, back: vi.fn() }),
  usePathname: () => "/backoffice/users/invite",
}));
// The form resolves its use case from the container, and the `users.grantAdmin` gate hydrates the session
// from `/me` through that same container. Dispatch by token and throw on an unknown one: a silently
// mis-stubbed token would leave the session null and make every "the checkbox is absent" assertion pass for
// the wrong reason.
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
  toastNotifier: {
    success: vi.fn(),
    error: vi.fn(),
    info: vi.fn(),
    warning: vi.fn(),
    dismissAll: vi.fn(),
  },
}));

import { InviteUserForm } from "@/app/backoffice/users/_components/InviteUserForm";
import { AuthProvider } from "@/context/shared/access/infrastructure/ui/AuthProvider";
import { useSession } from "@/context/shared/access/application/useSession";
import { Permission } from "@/context/shared/access/domain/Permission";
import { Role } from "@/context/shared/access/domain/Role";
import { UserStatus } from "@/context/shared/access/domain/UserStatus";
import { SharedProblemType } from "@/context/shared/error/domain/SharedProblemType";
import { HttpError } from "@/context/shared/http-client/domain/HttpError";
import { HttpStatus } from "@/context/shared/http-client/domain/HttpStatus";
import { toastNotifier } from "@/context/shared/notification/infrastructure/Toast";
import type { Identity } from "@/context/shared/access/domain/Identity";

const ADMIN_CHECKBOX = `invite-user-form__role-${Role.ADMIN}`;
const NO_SESSION = "none";

function identity(
  email: string,
  permissions: Permission[],
  status: UserStatus = UserStatus.ACTIVE,
): Identity {
  return {
    id: "0190ffff-aaaa-7bbb-8ccc-0d1e2f3a4b5c",
    email,
    status,
    roles: [Role.ADMIN],
    permissions,
  };
}

// Holds both capabilities — may invite and may mint another administrator.
const GRANTER = identity("granter@erpify.test", [
  Permission.USERS_INVITE,
  Permission.USERS_GRANT_ADMIN,
]);
// May invite, may not delegate the role: the discriminating row of the truth table.
const INVITER = identity("inviter@erpify.test", [Permission.USERS_INVITE]);
// Carries the permission but is barred at the status level, so the gate must still close.
const SUSPENDED_GRANTER = identity(
  "suspended@erpify.test",
  [Permission.USERS_INVITE, Permission.USERS_GRANT_ADMIN],
  UserStatus.SUSPENDED,
);

/**
 * Reports the hydrated identity. An absent checkbox alone cannot tell "authenticated without the permission"
 * apart from "session never resolved" — both hide it — so the probe pins which one the assertion observes.
 */
function SessionProbe() {
  const { session } = useSession();
  return <span data-testid="probe">{session?.user.email ?? NO_SESSION}</span>;
}

function renderForm() {
  renderWithIntl(
    <AuthProvider>
      <SessionProbe />
      <InviteUserForm />
    </AuthProvider>,
  );
}

/** The 409 a lost uniqueness race produces: a `Conflict`, and deliberately without `violations`. */
function conflict(): HttpError {
  return new HttpError({
    type: SharedProblemType.CONCURRENT_UNIQUE_WRITE,
    title: "That value was taken by a concurrent request.",
    status: HttpStatus.CONFLICT,
    instance: "0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5b",
    "correlation-id": "0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a6c",
    resource: "identity-user",
  });
}

function fillValidInvitation() {
  fireEvent.change(screen.getByTestId("invite-user-form__email"), {
    target: { value: "newbie@erpify.test" },
  });
  fireEvent.click(screen.getByTestId(`invite-user-form__role-${Role.EDITOR}`));
}

describe("InviteUserForm", () => {
  beforeEach(() => {
    vi.clearAllMocks();
    mocks.me.mockResolvedValue(GRANTER);
  });

  it("invites through the use case, toasts success and navigates to the list", async () => {
    mocks.inviteRun.mockResolvedValue(undefined);
    renderForm();

    fillValidInvitation();
    fireEvent.submit(screen.getByTestId("invite-user-form"));

    await waitFor(() => {
      expect(mocks.inviteRun).toHaveBeenCalledWith({
        email: "newbie@erpify.test",
        roles: [Role.EDITOR],
      });
    });
    expect(toastNotifier.success).toHaveBeenCalledWith("Invitation sent", {
      description: "newbie@erpify.test",
    });
    expect(mocks.push).toHaveBeenCalled();
  });

  it("maps a 422 email violation onto the email field and does not navigate", async () => {
    mocks.inviteRun.mockRejectedValue(
      new HttpError({
        type: "validation-failed",
        title: "Validation failed.",
        status: HttpStatus.UNPROCESSABLE_ENTITY,
        instance: "0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5b",
        "correlation-id": "0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a6c",
        violations: [{ field: "email", message: "This email is already in use." }],
      }),
    );
    renderForm();

    fillValidInvitation();
    fireEvent.submit(screen.getByTestId("invite-user-form"));

    expect(await screen.findByText("This email is already in use.")).toBeInTheDocument();
    expect(mocks.push).not.toHaveBeenCalled();
  });

  it.each(UNKNOWN_OUTCOMES)(
    "after a %s, sends the reader to the list before inviting again",
    async (_case, failure) => {
      mocks.inviteRun.mockRejectedValue(new HttpError(failure));
      renderForm();

      fillValidInvitation();
      fireEvent.submit(screen.getByTestId("invite-user-form"));

      const surface = await screen.findByTestId("invite-user-form__mutation-error");
      expect(surface).toHaveTextContent("It is not known whether the invitation was sent");
      expect(surface).toHaveTextContent("Look for them in the list of users");
    },
  );

  it("marks the email field and offers a retry when the address is taken mid-flight", async () => {
    mocks.inviteRun.mockRejectedValue(conflict());
    renderForm();

    fillValidInvitation();
    fireEvent.submit(screen.getByTestId("invite-user-form"));

    // Both surfaces, because they answer different questions: the field says WHICH input collided,
    // the persistent surface carries the only action that can resolve it.
    expect(
      await screen.findByText(
        "That email was just taken by another request. Try sending it again.",
      ),
    ).toBeInTheDocument();
    expect(screen.getByTestId("invite-user-form__mutation-error")).toBeInTheDocument();
    expect(screen.getByTestId("invite-user-form__conflict-retry")).toBeInTheDocument();
    expect(mocks.push).not.toHaveBeenCalled();
  });

  it("resubmits the invitation from the retry action", async () => {
    // The success is the default, not a second queued `Once`: `vi.clearAllMocks()` clears usage data
    // and leaves an unconsumed queue behind, so a `Once` this test failed to reach would serve the
    // NEXT test's first call and decide its outcome.
    mocks.inviteRun.mockRejectedValueOnce(conflict()).mockResolvedValue(undefined);
    renderForm();

    fillValidInvitation();
    fireEvent.submit(screen.getByTestId("invite-user-form"));

    fireEvent.click(await screen.findByTestId("invite-user-form__conflict-retry"));

    // The retry is what distinguishes this from a dead banner: the second attempt reaches the use
    // case with the same payload and, on success, completes the navigation the first one could not.
    await waitFor(() => expect(mocks.inviteRun).toHaveBeenCalledTimes(2));
    expect(mocks.inviteRun).toHaveBeenLastCalledWith({
      email: "newbie@erpify.test",
      roles: [Role.EDITOR],
    });
    await waitFor(() => expect(mocks.push).toHaveBeenCalled());
  });

  it("offers no retry action for a conflict the resubmit cannot resolve", async () => {
    mocks.inviteRun.mockRejectedValue(
      new HttpError({
        type: "user-already-member",
        title: "That user already belongs to the organization.",
        status: HttpStatus.CONFLICT,
        instance: "0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5b",
        "correlation-id": "0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a6c",
      }),
    );
    renderForm();

    fillValidInvitation();
    fireEvent.submit(screen.getByTestId("invite-user-form"));

    // A 409 alone must not mint the action — the branch keys off the type, so a sibling conflict
    // whose remedy is not a resubmit gets the surface without a button that cannot help.
    expect(await screen.findByTestId("invite-user-form__mutation-error")).toBeInTheDocument();
    expect(screen.queryByTestId("invite-user-form__conflict-retry")).not.toBeInTheDocument();
  });

  it("keeps the submit disabled from the send until the page changes, blocking a second submit", async () => {
    let resolveInvite: () => void = () => {};
    mocks.inviteRun.mockReturnValue(
      new Promise<void>((resolve) => {
        resolveInvite = resolve;
      }),
    );
    renderForm();

    fillValidInvitation();
    const submit = screen.getByTestId("invite-user-form__submit");
    fireEvent.submit(screen.getByTestId("invite-user-form"));

    // A disabled submit takes neither a second click nor Enter.
    expect(await screen.findByTestId("invite-user-form__submit-spinner")).toBeInTheDocument();
    expect(submit).toBeDisabled();
    expect(mocks.inviteRun).toHaveBeenCalledTimes(1);

    resolveInvite();
    await waitFor(() => expect(mocks.push).toHaveBeenCalled());
    expect(submit).toBeDisabled();
    expect(mocks.inviteRun).toHaveBeenCalledTimes(1);
  });
});

/**
 * Truth table of the ADMIN checkbox. Delegating the administrator role is its own capability, so the row that
 * matters is the one holding `users.invite` without `users.grantAdmin`: every other role stays offered there,
 * which is what separates "the gate closed" from "the roles failed to render".
 */
describe("InviteUserForm ADMIN role gate", () => {
  beforeEach(() => {
    vi.clearAllMocks();
  });

  it("offers the ADMIN checkbox to a session holding users.grantAdmin", async () => {
    mocks.me.mockResolvedValue(GRANTER);
    renderForm();

    expect(await screen.findByText(GRANTER.email)).toBeInTheDocument();
    expect(screen.getByTestId(ADMIN_CHECKBOX)).toBeInTheDocument();
  });

  it("hides the ADMIN checkbox from an inviter without users.grantAdmin, keeping every other role", async () => {
    mocks.me.mockResolvedValue(INVITER);
    renderForm();

    expect(await screen.findByText(INVITER.email)).toBeInTheDocument();
    expect(screen.queryByTestId(ADMIN_CHECKBOX)).not.toBeInTheDocument();
    for (const role of [Role.VIEWER, Role.EDITOR, Role.MANAGER, Role.AUDIT_READER]) {
      expect(screen.getByTestId(`invite-user-form__role-${role}`)).toBeInTheDocument();
    }
  });

  it("hides the ADMIN checkbox from a suspended holder of the permission", async () => {
    mocks.me.mockResolvedValue(SUSPENDED_GRANTER);
    renderForm();

    expect(await screen.findByText(SUSPENDED_GRANTER.email)).toBeInTheDocument();
    expect(screen.queryByTestId(ADMIN_CHECKBOX)).not.toBeInTheDocument();
  });

  it("hides the ADMIN checkbox when no session resolved", async () => {
    mocks.me.mockResolvedValue(null);
    renderForm();

    expect(await screen.findByText(NO_SESSION)).toBeInTheDocument();
    expect(screen.queryByTestId(ADMIN_CHECKBOX)).not.toBeInTheDocument();
    expect(screen.getByTestId(`invite-user-form__role-${Role.VIEWER}`)).toBeInTheDocument();
  });
});

const PASSWORD_FIELD = "invite-user-form__current-password";
const INVITER_PASSWORD = "inviterPassword1";

function fillAdminInvitation() {
  fireEvent.change(screen.getByTestId("invite-user-form__email"), {
    target: { value: "newadmin@erpify.test" },
  });
  fireEvent.click(screen.getByTestId(ADMIN_CHECKBOX));
}

/**
 * Granting ADMIN is proved with the inviter's own password, and only then. The field is the form's to show and
 * hide; what it sends is the use case's input, so these cases pin the input rather than the markup alone.
 */
describe("InviteUserForm current-password proof", () => {
  beforeEach(() => {
    vi.clearAllMocks();
    mocks.me.mockResolvedValue(GRANTER);
  });

  it("shows no password field until ADMIN is selected, and drops it when ADMIN is unchecked", async () => {
    renderForm();
    expect(await screen.findByText(GRANTER.email)).toBeInTheDocument();
    expect(screen.queryByTestId(PASSWORD_FIELD)).not.toBeInTheDocument();

    fireEvent.click(screen.getByTestId(ADMIN_CHECKBOX));
    expect(await screen.findByTestId(PASSWORD_FIELD)).toBeInTheDocument();

    fireEvent.click(screen.getByTestId(ADMIN_CHECKBOX));
    await waitFor(() => expect(screen.queryByTestId(PASSWORD_FIELD)).not.toBeInTheDocument());
  });

  it("keeps the field for any other role out of the page", async () => {
    renderForm();
    expect(await screen.findByText(GRANTER.email)).toBeInTheDocument();

    for (const role of [Role.VIEWER, Role.EDITOR, Role.MANAGER, Role.AUDIT_READER]) {
      fireEvent.click(screen.getByTestId(`invite-user-form__role-${role}`));
    }

    expect(screen.queryByTestId(PASSWORD_FIELD)).not.toBeInTheDocument();
  });

  it("masks the field and declares it a current password", async () => {
    renderForm();
    expect(await screen.findByText(GRANTER.email)).toBeInTheDocument();
    fireEvent.click(screen.getByTestId(ADMIN_CHECKBOX));

    const field = await screen.findByTestId(PASSWORD_FIELD);
    expect(field).toHaveAttribute("type", "password");
    expect(field).toHaveAttribute("autocomplete", "current-password");
  });

  it("refuses an ADMIN invitation with a blank password before any request leaves", async () => {
    renderForm();
    expect(await screen.findByText(GRANTER.email)).toBeInTheDocument();

    fillAdminInvitation();
    fireEvent.submit(screen.getByTestId("invite-user-form"));

    expect(await screen.findByText("Enter your current password.")).toBeInTheDocument();
    expect(mocks.inviteRun).not.toHaveBeenCalled();
  });

  it("sends the password with an ADMIN invitation", async () => {
    mocks.inviteRun.mockResolvedValue(undefined);
    renderForm();
    expect(await screen.findByText(GRANTER.email)).toBeInTheDocument();

    fillAdminInvitation();
    fireEvent.change(await screen.findByTestId(PASSWORD_FIELD), {
      target: { value: INVITER_PASSWORD },
    });
    fireEvent.submit(screen.getByTestId("invite-user-form"));

    await waitFor(() =>
      expect(mocks.inviteRun).toHaveBeenCalledWith({
        email: "newadmin@erpify.test",
        roles: [Role.ADMIN],
        currentPassword: INVITER_PASSWORD,
      }),
    );
    // Body only: the navigation that follows carries no trace of it.
    expect(JSON.stringify(mocks.push.mock.calls)).not.toContain(INVITER_PASSWORD);
  });

  it("leaves the password out when ADMIN was unchecked after it was typed", async () => {
    mocks.inviteRun.mockResolvedValue(undefined);
    renderForm();
    expect(await screen.findByText(GRANTER.email)).toBeInTheDocument();

    fillAdminInvitation();
    fireEvent.change(await screen.findByTestId(PASSWORD_FIELD), {
      target: { value: INVITER_PASSWORD },
    });
    fireEvent.click(screen.getByTestId(ADMIN_CHECKBOX));
    fireEvent.click(screen.getByTestId(`invite-user-form__role-${Role.EDITOR}`));
    fireEvent.submit(screen.getByTestId("invite-user-form"));

    await waitFor(() => expect(mocks.inviteRun).toHaveBeenCalled());
    const input = mocks.inviteRun.mock.calls[0][0] as Record<string, unknown>;
    expect(input).toEqual({ email: "newadmin@erpify.test", roles: [Role.EDITOR] });
    expect(JSON.stringify(input)).not.toContain(INVITER_PASSWORD);
  });

  it("answers a wrong password on the field, as a proof failure rather than a denial", async () => {
    mocks.inviteRun.mockRejectedValue(
      answeredInSpanish(
        new HttpError({
          type: "invalid-current-password",
          title: "The current password is incorrect.",
          status: HttpStatus.FORBIDDEN,
          instance: "0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5b",
          "correlation-id": "0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a6c",
        }),
      ),
    );
    renderForm();
    expect(await screen.findByText(GRANTER.email)).toBeInTheDocument();

    fillAdminInvitation();
    fireEvent.change(await screen.findByTestId(PASSWORD_FIELD), {
      target: { value: "wrongPassword1" },
    });
    fireEvent.submit(screen.getByTestId("invite-user-form"));

    expect(await screen.findByText("The current password is incorrect.")).toHaveAttribute(
      "lang",
      "es",
    );
    expect(screen.queryByTestId("invite-user-form__mutation-error")).not.toBeInTheDocument();
    expect(mocks.push).not.toHaveBeenCalled();
  });

  it("sends one request for two submits presented before the first settles", async () => {
    let resolveInvite: () => void = () => {};
    mocks.inviteRun.mockReturnValue(
      new Promise<void>((resolve) => {
        resolveInvite = resolve;
      }),
    );
    renderForm();
    expect(await screen.findByText(GRANTER.email)).toBeInTheDocument();

    fillAdminInvitation();
    fireEvent.change(await screen.findByTestId(PASSWORD_FIELD), {
      target: { value: INVITER_PASSWORD },
    });
    // Two presentations in the same tick, as holding Enter produces before the button greys out.
    const form = screen.getByTestId("invite-user-form");
    fireEvent.submit(form);
    fireEvent.submit(form);

    await waitFor(() => expect(mocks.inviteRun).toHaveBeenCalledTimes(1));
    resolveInvite();
    await waitFor(() => expect(mocks.push).toHaveBeenCalled());
    expect(mocks.inviteRun).toHaveBeenCalledTimes(1);
  });

  it("accepts a new submit once the first has settled", async () => {
    mocks.inviteRun.mockRejectedValueOnce(conflict()).mockResolvedValue(undefined);
    renderForm();
    expect(await screen.findByText(GRANTER.email)).toBeInTheDocument();

    fillAdminInvitation();
    fireEvent.change(await screen.findByTestId(PASSWORD_FIELD), {
      target: { value: INVITER_PASSWORD },
    });
    fireEvent.submit(screen.getByTestId("invite-user-form"));
    fireEvent.click(await screen.findByTestId("invite-user-form__conflict-retry"));

    await waitFor(() => expect(mocks.inviteRun).toHaveBeenCalledTimes(2));
  });

  it("shows a spent proof budget in the persistent error surface", async () => {
    mocks.inviteRun.mockRejectedValue(
      new HttpError({
        type: "too-many-requests",
        title: "Too many attempts.",
        status: HttpStatus.TOO_MANY_REQUESTS,
        instance: "0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5b",
        "correlation-id": "0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a6c",
      }),
    );
    renderForm();
    expect(await screen.findByText(GRANTER.email)).toBeInTheDocument();

    fillAdminInvitation();
    fireEvent.change(await screen.findByTestId(PASSWORD_FIELD), {
      target: { value: INVITER_PASSWORD },
    });
    fireEvent.submit(screen.getByTestId("invite-user-form"));

    expect(await screen.findByTestId("invite-user-form__mutation-error")).toBeInTheDocument();
    expect(mocks.push).not.toHaveBeenCalled();
  });
});
