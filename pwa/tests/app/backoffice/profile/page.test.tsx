import { describe, it, expect, vi } from "vitest";

vi.mock("next-intl/server", () => import("../../../_intlServer"));
import { fireEvent, screen, waitFor } from "@testing-library/react";
import type { Role } from "@/context/shared/access/domain/Role";
import type { Session } from "@/context/shared/access/domain/Session";
import { UserStatus } from "@/context/shared/access/domain/UserStatus";
import { AccessContext } from "@/context/shared/access/domain/AccessContext";
import { Locale } from "@/context/shared/i18n/domain/Locale";
import { Permission } from "@/context/shared/access/domain/Permission";

const SESSION: Session = {
  user: {
    id: "0190aaaa-bbbb-7ccc-8ddd-0e1f2a3b4c5d",
    email: "ada@erpify.test",
    status: UserStatus.ACTIVE,
    roles: ["ADMIN", "AUDIT_READER"],
    permissions: [Permission.USERS_READ],
  },
  roles: ["ADMIN", "AUDIT_READER"],
  permissions: [Permission.USERS_READ],
  context: AccessContext.BACKOFFICE,
};

let session: Session | null = SESSION;
const override = vi.hoisted(() => vi.fn());
vi.mock("@/context/shared/access/application/useSession", () => ({
  useSession: () => ({ session, status: "authenticated", override }),
}));

// The change-password form and the avatar control resolve their ports from the DI container; mock
// that boundary so mounting the page never reaches the network.
const changePassword = vi.fn();
const upload = vi.hoisted(() => vi.fn());
const remove = vi.hoisted(() => vi.fn());
vi.mock("@/context/shared/dependency-injection/infrastructure/Container", () => ({
  container: {
    get: (token: string) =>
      token === "ImageUploader"
        ? { upload, remove }
        : { changePassword: (...args: unknown[]) => changePassword(...args) },
  },
}));

import ProfilePage, { generateMetadata } from "@/app/backoffice/profile/page";
import { renderWithIntl } from "../../../_intl";

describe("Backoffice profile page", () => {
  it("declares the profile page title and keeps it out of search indexes", async () => {
    const metadata = await generateMetadata();
    expect(metadata.title).toBe("My profile");
    expect(metadata.robots).toMatchObject({ index: false });
  });

  it("renders the identity the session actually carries", () => {
    session = SESSION;

    renderWithIntl(<ProfilePage />);

    expect(screen.getByRole("heading", { level: 1, name: "My profile" })).toBeInTheDocument();
    expect(screen.getByTestId("account-profile__field-email")).toHaveTextContent("ada@erpify.test");
    expect(screen.getByTestId("account-profile__id")).toHaveTextContent(SESSION.user.id);
    expect(screen.getByTestId("account-profile__id-copy")).toBeInTheDocument();
    expect(screen.getByTestId("account-profile__role-ADMIN")).toBeInTheDocument();
    expect(screen.getByTestId("account-profile__role-AUDIT_READER")).toBeInTheDocument();
    expect(screen.getByTestId("account-profile__permission-users.read")).toBeInTheDocument();
  });

  it("names the roles in the reader's language, and declares a token it cannot name", () => {
    session = { ...SESSION, user: { ...SESSION.user, roles: ["ADMIN", "FUTURE_ROLE" as Role] } };

    renderWithIntl(<ProfilePage />, Locale.ES);

    const admin = screen.getByTestId("account-profile__role-ADMIN");
    expect(admin).toHaveTextContent("Administrador");
    expect(admin).not.toHaveAttribute("lang");
    const unknown = screen.getByTestId("account-profile__role-FUTURE_ROLE");
    expect(unknown).toHaveTextContent("FUTURE_ROLE");
    expect(unknown).toHaveAttribute("lang", "en");
    expect(screen.getByTestId("account-profile__permission-users.read")).toHaveTextContent(
      "users.read",
    );
  });

  // `Identity.status` is synthesised client-side from the 200 — /me never sends it — so
  // rendering it would assert something the response did not say.
  it("renders no status field for the identity", () => {
    session = SESSION;

    renderWithIntl(<ProfilePage />);

    expect(screen.queryByText("Status")).not.toBeInTheDocument();
    expect(screen.queryByText(UserStatus.ACTIVE)).not.toBeInTheDocument();
  });

  it("mounts the change-password form under the security heading", () => {
    session = SESSION;

    renderWithIntl(<ProfilePage />);

    expect(screen.getByRole("heading", { level: 2, name: "Security" })).toBeInTheDocument();
    expect(screen.getByTestId("change-password-form")).toBeInTheDocument();
  });

  /**
   * An identity with neither roles nor permissions is reachable — an ACTIVE account an administrator has
   * stripped — and the surface must say so rather than render two empty rows that read as a loading state.
   */
  it("names the empty state when the identity carries no roles and no permissions", () => {
    // The view reads `session.user`, not the envelope's top-level mirrors, so the emptiness has to be
    // arranged where it is actually read.
    session = { ...SESSION, user: { ...SESSION.user, roles: [], permissions: [] } };

    renderWithIntl(<ProfilePage />);

    expect(screen.getByText("No roles assigned")).toBeInTheDocument();
    expect(screen.getByText("No permissions granted")).toBeInTheDocument();
    session = SESSION;
  });

  it("renders nothing while there is no resolved session", () => {
    session = null;

    const { container: mounted } = renderWithIntl(<ProfilePage />);

    expect(mounted.textContent).toBe("");
    session = SESSION;
  });

  describe("avatar", () => {
    const AVATAR_PATH = `/api/v1/backoffice/users/${SESSION.user.id}/avatar`;

    it("offers the signed-in user their own avatar, read from their own route", () => {
      session = SESSION;

      renderWithIntl(<ProfilePage />);

      expect(screen.getByRole("heading", { level: 2, name: "Avatar" })).toBeInTheDocument();
      expect(screen.getByTestId("account-profile__avatar-field__preview__image")).toHaveAttribute(
        "src",
        AVATAR_PATH,
      );
    });

    describe("when the session says whether an avatar is held", () => {
      const withAvatar = (hasAvatar: boolean): Session => ({
        ...SESSION,
        user: { ...SESSION.user, hasAvatar },
      });

      it("requests no image and offers upload only when none is held", () => {
        session = withAvatar(false);

        renderWithIntl(<ProfilePage />);

        expect(
          screen.queryByTestId("account-profile__avatar-field__preview__image"),
        ).not.toBeInTheDocument();
        expect(screen.getByTestId("account-profile__avatar-field__pick")).toHaveTextContent(
          "Upload avatar",
        );
        expect(
          screen.queryByTestId("account-profile__avatar-field__remove"),
        ).not.toBeInTheDocument();
      });

      it("keeps replace and remove when the read of a held avatar fails, instead of reading it as none", () => {
        session = withAvatar(true);
        renderWithIntl(<ProfilePage />);

        fireEvent.error(screen.getByTestId("account-profile__avatar-field__preview__image"));

        expect(
          screen.getByTestId("account-profile__avatar-field__preview__placeholder"),
        ).toHaveTextContent("AD");
        expect(screen.getByTestId("account-profile__avatar-field__pick")).toHaveTextContent(
          "Replace avatar",
        );
        expect(screen.getByTestId("account-profile__avatar-field__remove")).toBeInTheDocument();
      });

      it("reports a write to the session, so a return to the profile does not seed the old answer", async () => {
        session = withAvatar(false);
        override.mockClear();
        upload.mockResolvedValue({ imageId: "0190e2e5-5050-7050-8050-0000000000aa" });
        remove.mockResolvedValue(undefined);
        renderWithIntl(<ProfilePage />);

        fireEvent.change(screen.getByTestId("account-profile__avatar-field__input"), {
          target: {
            files: [new File([new Uint8Array([137, 80, 78, 71])], "me.png", { type: "image/png" })],
          },
        });
        await waitFor(() =>
          expect(override).toHaveBeenLastCalledWith({
            user: { hasAvatar: true, avatarRevision: expect.any(Number) },
          }),
        );
        fireEvent.click(screen.getByTestId("account-profile__avatar-field__remove"));

        await waitFor(() =>
          expect(override).toHaveBeenLastCalledWith({
            user: { hasAvatar: false, avatarRevision: expect.any(Number) },
          }),
        );
        expect(override).toHaveBeenCalledTimes(2);
      });
    });

    it("falls back to the initials of the email when the read finds none, and writes to the own route", async () => {
      session = SESSION;
      upload.mockResolvedValue({ imageId: "0190e2e5-5050-7050-8050-0000000000aa" });
      renderWithIntl(<ProfilePage />);

      fireEvent.error(screen.getByTestId("account-profile__avatar-field__preview__image"));

      expect(
        screen.getByTestId("account-profile__avatar-field__preview__placeholder"),
      ).toHaveTextContent("AD");
      fireEvent.change(screen.getByTestId("account-profile__avatar-field__input"), {
        target: {
          files: [new File([new Uint8Array([137, 80, 78, 71])], "me.png", { type: "image/png" })],
        },
      });
      await waitFor(() => expect(upload).toHaveBeenCalledTimes(1));
      expect(upload.mock.calls[0][0]).toBe(AVATAR_PATH);
    });
  });
});
