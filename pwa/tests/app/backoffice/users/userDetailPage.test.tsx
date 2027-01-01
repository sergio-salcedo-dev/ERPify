import { describe, it, expect, beforeEach, vi } from "vitest";
import { act, fireEvent, screen, waitFor, within } from "@testing-library/react";
import { renderWithIntl } from "../../../_intl";

const find = vi.hoisted(() => vi.fn());
const me = vi.hoisted(() => vi.fn());
const upload = vi.hoisted(() => vi.fn());
const remove = vi.hoisted(() => vi.fn());
const changeStatus = vi.hoisted(() => vi.fn());

// The page reads its item through `useResourceItem`, which resolves the repository from the container; the
// `Can` gate hydrates the session from `/me` through the same container. Dispatch by token, and throw on an
// unknown one: the read call site swallows exceptions, so a silently mis-stubbed token would degrade the view
// to an error state and let a "no request was issued" assertion pass for the wrong reason.
vi.mock("@/context/shared/dependency-injection/infrastructure/Container", () => ({
  container: {
    get: (token: string) => {
      if (token === "BackOfficeUserRepository") return { find };
      if (token === "IdentityRepository") return { me: (...args: unknown[]) => me(...args) };
      if (token === "SessionsRepository") return { revokeCurrent: vi.fn() };
      if (token === "BackOfficeChangeUserStatus") return { run: changeStatus };
      if (token === "BackOfficeFulfilIdentityErasure") return { run: async () => {} };
      if (token === "BackOfficeRemoveUserFromOrganization") return { run: async () => {} };
      if (token === "ImageUploader") return { upload, remove };
      throw new Error(`Unexpected container token: ${token}`);
    },
  },
}));

// `UserEraseControl` reaches for the router once the detail reaches its ready state.
vi.mock("next/navigation", () => ({
  useParams: () => ({ id: "0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5c" }),
  useRouter: () => ({ push: vi.fn(), refresh: vi.fn(), back: vi.fn() }),
  usePathname: () => "/backoffice/users/0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5c",
}));

import UserDetailPage from "@/app/backoffice/users/[id]/page";
import { AuthProvider } from "@/context/shared/access/infrastructure/ui/AuthProvider";
import { useSession } from "@/context/shared/access/application/useSession";
import { Permission } from "@/context/shared/access/domain/Permission";
import { Role } from "@/context/shared/access/domain/Role";
import { UserStatus } from "@/context/shared/access/domain/UserStatus";
import { User } from "@/context/backoffice/user/domain/User";
import { HttpError } from "@/context/shared/http-client/domain/HttpError";
import type { Identity } from "@/context/shared/access/domain/Identity";
import type { ProblemDetails } from "@/context/shared/error/domain/ProblemDetails";

const ADMIN: Identity = {
  id: "0190ffff-aaaa-7bbb-8ccc-0d1e2f3a4b5c",
  email: "admin@erpify.test",
  status: UserStatus.ACTIVE,
  roles: [Role.ADMIN],
  permissions: [Permission.USERS_READ],
};

const SUBJECT = new User(
  "0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5c",
  "member@erpify.test",
  UserStatus.ACTIVE,
  [Role.VIEWER],
  "2026-07-01T10:00:00+00:00",
  "2026-07-02T11:00:00+00:00",
);

const VIEWER: Identity = {
  id: "0190ffff-aaaa-7bbb-8ccc-0d1e2f3a4b5d",
  email: "viewer@erpify.test",
  status: UserStatus.ACTIVE,
  roles: [Role.VIEWER],
  permissions: [],
};

function problem(status: number, type: string): ProblemDetails {
  return {
    type,
    title: "Something went wrong.",
    status,
    instance: "0190ffff-aaaa-7bbb-8ccc-0d1e2f3a4b60",
    "correlation-id": "0190ffff-aaaa-7bbb-8ccc-0d1e2f3a4b61",
  };
}

describe("UserDetailPage error states", () => {
  beforeEach(() => {
    vi.clearAllMocks();
    me.mockResolvedValue(ADMIN);
  });

  it("reports a 404 as a user that may have been deleted", async () => {
    find.mockRejectedValue(new HttpError(problem(404, "user-not-found")));

    renderWithIntl(
      <AuthProvider>
        <UserDetailPage />
      </AuthProvider>,
    );

    expect(await screen.findByTestId("users-detail__not-found")).toBeInTheDocument();
    expect(screen.queryByTestId("users-detail__error")).not.toBeInTheDocument();
  });

  it("does not claim a deletion when the load fails for any other reason", async () => {
    // A transport blip or a 500 right after a successful mutation must not read as "this user is gone".
    find.mockRejectedValue(new HttpError(problem(500, "unhandled-exception")));

    renderWithIntl(
      <AuthProvider>
        <UserDetailPage />
      </AuthProvider>,
    );

    expect(await screen.findByTestId("users-detail__error")).toBeInTheDocument();
    expect(screen.queryByTestId("users-detail__not-found")).not.toBeInTheDocument();
  });

  it("offers a retry when the failure carries no problem envelope", async () => {
    find.mockRejectedValue(new Error("network down"));

    renderWithIntl(
      <AuthProvider>
        <UserDetailPage />
      </AuthProvider>,
    );

    expect(await screen.findByTestId("users-detail__error")).toBeInTheDocument();
    expect(screen.getByTestId("users-detail__retry")).toBeInTheDocument();
    expect(screen.queryByTestId("users-detail__not-found")).not.toBeInTheDocument();
  });
});

/**
 * Reports the hydrated identity. A denied render alone cannot tell "authenticated without the permission"
 * apart from "session never resolved" — both produce the same fallback — so the probe pins which one the
 * assertion is actually observing.
 */
function SessionProbe() {
  const { session } = useSession();
  return <span data-testid="probe">{session?.user.email ?? "none"}</span>;
}

describe("UserDetailPage ready state", () => {
  beforeEach(() => {
    vi.clearAllMocks();
    me.mockResolvedValue(ADMIN);
  });

  it("renders the identity once the read resolves", async () => {
    find.mockResolvedValue(SUBJECT);

    renderWithIntl(
      <AuthProvider>
        <UserDetailPage />
      </AuthProvider>,
    );

    expect(await screen.findByTestId("users-detail__email")).toHaveTextContent(SUBJECT.email);
    expect(screen.getByTestId("users-detail__field-email")).toHaveTextContent(SUBJECT.email);
    // An address is one long word, which would push the page sideways on a phone.
    expect(screen.getByTestId("users-detail__field-email")).toHaveClass("break-words");
    expect(screen.getByTestId("users-detail__id")).toHaveTextContent(SUBJECT.id);
    expect(screen.getByTestId("users-detail__field-roles")).toBeInTheDocument();
    expect(screen.getByTestId("users-detail__field-created")).toBeInTheDocument();
    expect(screen.queryByTestId("users-detail__error")).not.toBeInTheDocument();
  });

  // Nobody has accepted, so there is nobody whose roles, access or second factor could be changed.
  it.each([
    [UserStatus.ACTIVE, true],
    [UserStatus.INVITED, false],
  ])("offers the acts on a member to somebody %s: %s", async (status, offered) => {
    me.mockResolvedValue({
      ...ADMIN,
      permissions: [
        Permission.USERS_READ,
        Permission.USERS_CHANGE_ROLES,
        Permission.USERS_CHANGE_STATUS,
      ],
    });
    find.mockResolvedValue(
      new User(
        SUBJECT.id,
        SUBJECT.email,
        status,
        SUBJECT.roles,
        SUBJECT.createdAt,
        SUBJECT.updatedAt,
      ),
    );

    renderWithIntl(
      <AuthProvider>
        <UserDetailPage />
      </AuthProvider>,
    );

    expect(await screen.findByTestId("users-detail__email")).toBeInTheDocument();
    expect(screen.queryAllByTestId("user-roles")).toHaveLength(offered ? 1 : 0);
    expect(screen.queryAllByTestId("users-detail__pending")).toHaveLength(offered ? 0 : 1);
  });

  it("re-reads the identity when the operator retries a failure", async () => {
    find.mockRejectedValueOnce(new Error("network down")).mockResolvedValueOnce(SUBJECT);

    renderWithIntl(
      <AuthProvider>
        <UserDetailPage />
      </AuthProvider>,
    );

    fireEvent.click(await screen.findByTestId("users-detail__retry"));

    expect(await screen.findByTestId("users-detail__email")).toHaveTextContent(SUBJECT.email);
    expect(find).toHaveBeenCalledTimes(2);
  });
});

describe("UserDetailPage after a change", () => {
  const SUSPENDED = new User(
    SUBJECT.id,
    SUBJECT.email,
    UserStatus.SUSPENDED,
    [Role.VIEWER],
    SUBJECT.createdAt,
    SUBJECT.updatedAt,
  );

  beforeEach(() => {
    vi.clearAllMocks();
    find.mockReset();
    me.mockResolvedValue({
      ...ADMIN,
      permissions: [
        Permission.USERS_READ,
        Permission.USERS_CHANGE_ROLES,
        Permission.USERS_CHANGE_STATUS,
      ],
    });
    changeStatus.mockResolvedValue(SUSPENDED);
  });

  async function suspend({ isTicking = true } = {}): Promise<void> {
    renderWithIntl(
      <AuthProvider>
        <UserDetailPage />
      </AuthProvider>,
    );
    const manager = await screen.findByTestId(`user-roles__role-${Role.MANAGER}`);
    if (isTicking) fireEvent.click(manager);
    fireEvent.click(screen.getByTestId("user-status__save"));
    fireEvent.change(await screen.findByTestId("user-status__password"), {
      target: { value: "the-password" },
    });
    fireEvent.click(screen.getByTestId("user-status__confirm"));
    await waitFor(() => expect(find).toHaveBeenCalledTimes(2));
  }

  it("keeps the page, and the roles ticked and not saved, while it reads the user again", async () => {
    let answer: (user: User) => void = () => {};
    find.mockResolvedValueOnce(SUBJECT).mockReturnValueOnce(
      new Promise<User>((resolve) => {
        answer = resolve;
      }),
    );

    await suspend();

    expect(screen.queryByTestId("users-detail__loading")).toBeNull();
    expect(screen.getByTestId(`user-roles__role-${Role.MANAGER}`)).toBeChecked();

    answer(SUSPENDED);

    await waitFor(() =>
      expect(screen.getByTestId("user-status__save")).toHaveTextContent("Reinstate"),
    );
    expect(screen.getByTestId(`user-roles__role-${Role.MANAGER}`)).toBeChecked();
  });

  it("says that what it shows may be old when the new read fails, and lets the reader try again", async () => {
    find
      .mockResolvedValueOnce(SUBJECT)
      .mockRejectedValueOnce(new HttpError(problem(500, "unhandled-exception")))
      .mockResolvedValueOnce(SUSPENDED);

    await suspend();

    expect(
      within(screen.getByTestId("users-detail__stale")).getByRole("alert"),
    ).toBeInTheDocument();
    expect(screen.getByTestId("users-detail__email")).toHaveTextContent(SUBJECT.email);

    act(() => screen.getByTestId("users-detail__retry").focus());
    fireEvent.click(screen.getByTestId("users-detail__retry"));

    await waitFor(() => expect(screen.queryByTestId("users-detail__stale")).toBeNull());
    expect(screen.getByTestId("users-detail")).toHaveFocus();
    await waitFor(() =>
      expect(screen.getByTestId("user-status__save")).toHaveTextContent("Reinstate"),
    );
  });

  it("keeps saying so, with the reason of the server, until a read succeeds", async () => {
    let answer: (user: User) => void = () => {};
    find
      .mockResolvedValueOnce(SUBJECT)
      .mockRejectedValueOnce(new HttpError(problem(500, "unhandled-exception")))
      .mockReturnValueOnce(
        new Promise<User>((resolve) => {
          answer = resolve;
        }),
      );
    await suspend();
    const notice = await screen.findByTestId("users-detail__stale");
    expect(notice).toHaveTextContent("Something went wrong.");
    expect(notice).toHaveTextContent("0190ffff-aaaa-7bbb-8ccc-0d1e2f3a4b61");

    const retry = screen.getByTestId("users-detail__retry");
    fireEvent.click(retry);
    fireEvent.click(retry);

    expect(notice).toBeInTheDocument();
    expect(notice).toHaveTextContent("Something went wrong.");
    expect(retry).toHaveAttribute("aria-disabled", "true");
    expect(find).toHaveBeenCalledTimes(3);

    await act(async () => answer(SUSPENDED));
    expect(screen.queryByTestId("users-detail__stale")).toBeNull();
  });

  it("does not keep a user the operator may no longer see", async () => {
    find
      .mockResolvedValueOnce(SUBJECT)
      .mockRejectedValueOnce(new HttpError(problem(403, "forbidden")));

    await suspend();

    expect(await screen.findByTestId("users-detail__error")).toHaveTextContent(
      "Something went wrong.",
    );
    expect(screen.queryByTestId("users-detail__email")).toBeNull();
  });

  it.each(["erase", "remove"] as const)(
    "offers nothing else on a user that is gone while the list is on its way: %s",
    async (gone) => {
      me.mockResolvedValue({
        ...ADMIN,
        permissions: [
          Permission.USERS_READ,
          Permission.USERS_CHANGE_ROLES,
          Permission.USERS_CHANGE_STATUS,
          Permission.USERS_RESET_SECOND_FACTOR,
          Permission.USERS_ERASE,
        ],
      });
      find.mockResolvedValue(User.fromPrimitives({ ...SUBJECT, secondFactorEnabled: true }));
      renderWithIntl(
        <AuthProvider>
          <UserDetailPage />
        </AuthProvider>,
      );
      fireEvent.click(await screen.findByTestId(`user-${gone}__trigger`));
      fireEvent.change(await screen.findByTestId(`user-${gone}__confirm-input`), {
        target: { value: SUBJECT.email },
      });
      fireEvent.click(screen.getByTestId(`user-${gone}__confirm`));
      fireEvent.change(await screen.findByTestId(`user-${gone}-proof__password`), {
        target: { value: "the-password" },
      });
      fireEvent.click(screen.getByTestId(`user-${gone}-proof__confirm`));

      await waitFor(() => expect(screen.getByTestId("user-erase__trigger")).toBeDisabled());
      for (const control of [
        "user-remove__trigger",
        "user-roles__save",
        "user-status__save",
        "user-second-factor__reset",
      ]) {
        expect(screen.getByTestId(control)).toBeDisabled();
      }
    },
  );

  it("follows roles somebody else changed meanwhile, when none was touched here", async () => {
    find
      .mockResolvedValueOnce(SUBJECT)
      .mockResolvedValueOnce(
        new User(
          SUBJECT.id,
          SUBJECT.email,
          UserStatus.SUSPENDED,
          [Role.EDITOR],
          SUBJECT.createdAt,
          SUBJECT.updatedAt,
        ),
      );

    await suspend({ isTicking: false });

    await waitFor(() =>
      expect(screen.getByTestId(`user-roles__role-${Role.EDITOR}`)).toBeChecked(),
    );
    expect(screen.getByTestId(`user-roles__role-${Role.VIEWER}`)).not.toBeChecked();
  });

  it("does not keep a user the new read no longer finds", async () => {
    find
      .mockResolvedValueOnce(SUBJECT)
      .mockRejectedValueOnce(new HttpError(problem(404, "user-not-found")));

    await suspend();

    expect(await screen.findByTestId("users-detail__not-found")).toBeInTheDocument();
    expect(screen.queryByTestId("users-detail__email")).toBeNull();
  });
});

describe("UserDetailPage authorization gate", () => {
  beforeEach(() => {
    vi.clearAllMocks();
  });

  it("issues no request when the authenticated session lacks the permission", async () => {
    me.mockResolvedValue(VIEWER);

    renderWithIntl(
      <AuthProvider>
        <SessionProbe />
        <UserDetailPage />
      </AuthProvider>,
    );

    expect(await screen.findByTestId("probe")).toHaveTextContent(VIEWER.email);
    expect(await screen.findByText("Access denied")).toBeInTheDocument();
    expect(find).not.toHaveBeenCalled();
  });
});

describe("UserDetailPage avatar", () => {
  const SELF_ID = "0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5c";
  const OWN_SESSION: Identity = { ...ADMIN, id: SELF_ID };

  function holding(hasAvatar: boolean): User {
    return new User(
      SUBJECT.id,
      SUBJECT.email,
      SUBJECT.status,
      SUBJECT.roles,
      SUBJECT.createdAt,
      SUBJECT.updatedAt,
      hasAvatar,
    );
  }

  function renderDetail() {
    return renderWithIntl(
      <AuthProvider>
        <UserDetailPage />
      </AuthProvider>,
    );
  }

  beforeEach(() => {
    vi.clearAllMocks();
  });

  it("shows another user's avatar read-only, with no way to change it", async () => {
    me.mockResolvedValue(ADMIN);
    find.mockResolvedValue(holding(true));

    renderDetail();

    const image = await screen.findByTestId("users-detail__avatar__image");
    expect(image).toHaveAttribute(
      "src",
      `/api/v1/backoffice/users/${SUBJECT.id}/avatar?v=${Date.parse(SUBJECT.updatedAt)}`,
    );
    expect(screen.queryByTestId("users-detail__avatar-field")).not.toBeInTheDocument();
    expect(screen.queryByTestId("users-detail__avatar-field__input")).not.toBeInTheDocument();
  });

  it("shows the monogram, and reads no image, for a user holding none", async () => {
    me.mockResolvedValue(ADMIN);
    find.mockResolvedValue(holding(false));

    renderDetail();

    expect(await screen.findByTestId("users-detail__avatar__placeholder")).toHaveTextContent("ME");
    expect(screen.queryByTestId("users-detail__avatar__image")).not.toBeInTheDocument();
  });

  it("offers the user their own avatar control, seeded from the row", async () => {
    me.mockResolvedValue(OWN_SESSION);
    find.mockResolvedValue(holding(true));

    renderDetail();

    expect(await screen.findByTestId("users-detail__avatar-field")).toBeInTheDocument();
    expect(screen.getByTestId("users-detail__avatar-field__remove")).toBeInTheDocument();
    expect(screen.queryByTestId("users-detail__avatar__image")).not.toBeInTheDocument();
  });

  describe("when the user writes their own avatar from their detail page", () => {
    /** What the session holds about the avatar, which is what the top bar reads. */
    function SessionAvatarProbe() {
      const { session } = useSession();
      return (
        <span
          data-testid="session-avatar"
          data-holds={String(session?.user.hasAvatar)}
          data-revision={String(session?.user.avatarRevision)}
        />
      );
    }

    function renderOwnDetail() {
      return renderWithIntl(
        <AuthProvider>
          <SessionAvatarProbe />
          <UserDetailPage />
        </AuthProvider>,
      );
    }

    it("tells the session an avatar is held, under a revision, after an upload", async () => {
      me.mockResolvedValue({ ...OWN_SESSION, hasAvatar: false });
      find.mockResolvedValue(holding(false));
      upload.mockResolvedValue({ imageId: "0190e2e5-5050-7050-8050-0000000000aa" });
      renderOwnDetail();

      fireEvent.change(await screen.findByTestId("users-detail__avatar-field__input"), {
        target: {
          files: [new File([new Uint8Array([137, 80, 78, 71])], "me.png", { type: "image/png" })],
        },
      });

      const probe = screen.getByTestId("session-avatar");
      await waitFor(() => expect(probe).toHaveAttribute("data-holds", "true"));
      expect(Number(probe.getAttribute("data-revision"))).toBeGreaterThan(0);
    });

    it("tells the session none is held after a removal", async () => {
      me.mockResolvedValue({ ...OWN_SESSION, hasAvatar: true });
      find.mockResolvedValue(holding(true));
      remove.mockResolvedValue(undefined);
      renderOwnDetail();

      fireEvent.click(await screen.findByTestId("users-detail__avatar-field__remove"));

      const probe = screen.getByTestId("session-avatar");
      await waitFor(() => expect(probe).toHaveAttribute("data-holds", "false"));
      expect(Number(probe.getAttribute("data-revision"))).toBeGreaterThan(0);
    });
  });
});
