import type { ReactElement } from "react";
import { beforeEach, describe, expect, it, vi } from "vitest";
import { act, fireEvent, screen } from "@testing-library/react";

const router = { push: vi.fn(), replace: vi.fn(), refresh: vi.fn() };
vi.mock("next/navigation", () => ({
  useRouter: () => router,
  useSearchParams: () => new URLSearchParams(window.location.search),
  usePathname: () => "/",
  useParams: () => ({ id: "0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5c" }),
}));
vi.mock("@/context/shared/access/application/useSession", () => ({
  useSession: () => ({
    login: vi.fn(),
    refresh: vi.fn(),
    status: "unauthenticated",
    session: null,
  }),
}));
vi.mock("@/context/shared/dependency-injection/infrastructure/Container", () => ({
  container: {
    get: () => ({
      run: () => new Promise(() => {}),
      find: async () => ({
        id: "0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5c",
        email: "invited@erpify.test",
        status: "INVITED",
        roles: ["VIEWER"],
      }),
    }),
  },
}));

import { AcceptWithAccountForm } from "@/app/(auth)/_components/AcceptWithAccountForm";
import { TokenActionScreen } from "@/app/(auth)/_components/TokenActionScreen";
import { UserDetailView } from "@/app/backoffice/users/_components/UserDetailView";
import { ForgotPasswordForm } from "@/app/(auth)/_components/ForgotPasswordForm";
import { LoginForm } from "@/app/(auth)/_components/LoginForm";
import { RecoveryRedeemedNextStep } from "@/app/backoffice/_components/RecoveryRedeemedNextStep";
import { ChangePasswordForm } from "@/app/backoffice/profile/_components/ChangePasswordForm";
import { markRecoveryRedeemed } from "@/context/backoffice/user/application/recoveryRedeemedNotice";
import { SessionExpiryCurtain } from "@/context/shared/access/infrastructure/ui/SessionExpiryCurtain";
import { AccessWall, AccessWallVariant } from "@/context/shared/error/infrastructure/ui/AccessWall";
import { Locale } from "@/context/shared/i18n/domain/Locale";
import { CATALOGUES } from "@/context/shared/i18n/infrastructure/catalogues";
import {
  claimDeparture,
  DepartureReason,
  releaseDeparture,
} from "@/context/shared/navigation/application/departure";
import { renderWithIntl } from "../_intl";

/**
 * Copy that sends a person to a step is a promise about a route. Each row finds the link by the name it is
 * given in that language and reads where it goes, so a translation that drops the link, or a link renamed
 * away from the sentence that quotes it, reds here.
 */
interface Step {
  surface: string;
  render: ReactElement;
  name: Record<Locale, string>;
  href: string;
}

const STEPS: Step[] = [
  {
    surface: "sign-in, to the password reset",
    render: <LoginForm />,
    name: { en: "Forgot password?", es: "¿Has olvidado tu contraseña?" },
    href: "/forgot-password",
  },
  {
    surface: "an invitation to somebody with an account, to the password reset",
    render: <AcceptWithAccountForm token="t" onAccepted={vi.fn()} onRefused={vi.fn()} />,
    name: { en: "Forgot password?", es: "¿Has olvidado tu contraseña?" },
    href: "/forgot-password",
  },
  {
    surface: "sign-in, to the recovery secret",
    render: <LoginForm />,
    name: { en: "Use a recovery secret", es: "Usar un secreto de recuperación" },
    href: "/recovery",
  },
  {
    surface: "the password reset, back to sign-in",
    render: <ForgotPasswordForm />,
    name: { en: "Back to sign in", es: "Volver al inicio de sesión" },
    href: "/login",
  },
  {
    surface: "a suspended account, to sign-in",
    render: <AccessWall variant={AccessWallVariant.SUSPENDED} />,
    name: { en: "Sign in", es: "Iniciar sesión" },
    href: "/login",
  },
  {
    surface: "a password saved without access, to sign-in",
    render: <AccessWall variant={AccessWallVariant.PASSWORD_SET_SUSPENDED} />,
    name: { en: "Sign in", es: "Iniciar sesión" },
    href: "/login",
  },
  {
    surface: "an invitation to somebody who belongs already, to sign-in",
    render: <AccessWall variant={AccessWallVariant.ALREADY_MEMBER} />,
    name: { en: "Sign in", es: "Iniciar sesión" },
    href: "/login",
  },
  {
    surface: "a dead reset link, to a new one",
    render: <AccessWall variant={AccessWallVariant.INVALID_RESET_LINK} />,
    name: { en: "Request a new link", es: "Solicitar un enlace nuevo" },
    href: "/forgot-password",
  },
  {
    surface: "a dead invitation, to the entry point",
    render: <AccessWall variant={AccessWallVariant.INVALID_LINK} />,
    name: { en: "Request a new invitation", es: "Solicitar una invitación nueva" },
    href: "/",
  },
  {
    surface: "a password change, to the other sessions first",
    render: <ChangePasswordForm />,
    name: { en: "Active sessions", es: "Sesiones activas" },
    href: "/backoffice/profile/sessions",
  },
  {
    surface: "a redeemed secret, to a new password",
    render: <RecoveryRedeemedNextStep />,
    name: { en: "Forgot password", es: "Restablecer contraseña" },
    href: "/forgot-password",
  },
  {
    surface: "a redeemed secret, to the profile",
    render: <RecoveryRedeemedNextStep />,
    name: { en: "Open your profile", es: "Abrir tu perfil" },
    href: "/backoffice/profile",
  },
];

beforeEach(() => {
  window.history.replaceState(null, "", "/");
  releaseDeparture();
  markRecoveryRedeemed();
});

describe.each(Object.values(Locale))("a step the copy names is reachable (%s)", (locale) => {
  it.each(STEPS)("from $surface", ({ render, name, href }) => {
    renderWithIntl(render, locale);

    expect(screen.getByRole("link", { name: name[locale] })).toHaveAttribute("href", href);
  });

  it("from a pending invitation, to the list that takes it back or sends it again", async () => {
    renderWithIntl(<UserDetailView />, locale);
    const { users, routes } = CATALOGUES[locale];

    expect(await screen.findByTestId("users-detail__pending")).toHaveTextContent(
      users.detail.pending,
    );
    // The sentence sends the reader to the users, by the name that the way back carries.
    const list = routes.users.toLocaleLowerCase(locale);
    expect(users.detail.pending.toLocaleLowerCase(locale)).toContain(list);
    expect(users.back.toLocaleLowerCase(locale)).toContain(list);
    expect(screen.getByRole("link", { name: users.back })).toHaveAttribute(
      "href",
      "/backoffice/users",
    );
  });

  it("from an invitation, to the account the reader has, and back", () => {
    window.history.replaceState(null, "", "/accept-invitation?token=t");
    renderWithIntl(<TokenActionScreen />, locale);
    const { auth } = CATALOGUES[locale];

    fireEvent.click(screen.getByRole("button", { name: auth.accept.haveAccount }));
    expect(screen.getByRole("heading", { level: 1 })).toHaveTextContent(
      auth.acceptWithAccount.titleChosen,
    );
    fireEvent.click(screen.getByRole("button", { name: auth.acceptWithAccount.noAccount }));
    expect(screen.getByRole("heading", { level: 1 })).toHaveTextContent(auth.accept.title);
  });

  it("from an expired session, to sign-in", () => {
    renderWithIntl(
      <SessionExpiryCurtain>
        <p>Content</p>
      </SessionExpiryCurtain>,
      locale,
    );
    act(() => {
      claimDeparture(DepartureReason.SESSION_EXPIRED);
    });

    const link = screen.getByRole("link", { name: CATALOGUES[locale].auth.expired.signIn });
    expect(link).toHaveAttribute("href", expect.stringMatching(/^\/login/));
  });
});

describe.each(Object.values(Locale))("copy quotes the names its steps carry (%s)", (locale) => {
  const { auth, profile, routes, shell, users } = CATALOGUES[locale];

  it("the sessions page is called what the password copy calls it", () => {
    expect(profile.sessions.active).toBe(routes.sessions);
    expect(profile.password.changed).toContain(routes.sessions);
  });

  it("the second-factor panel and the control that resets it for somebody else share a name", () => {
    expect(users.factor.title).toBe(profile.factor.title);
    expect(auth.secondStep.title).toBe(profile.factor.title);
  });

  it("the menu, the sign-in screen and the recovery panel speak of one recovery secret", () => {
    const named = profile.secret.title.toLocaleLowerCase(locale);
    expect(auth.login.useRecoverySecret.toLocaleLowerCase(locale)).toContain(named);
    expect(auth.redeem.title.toLocaleLowerCase(locale)).toContain(named);
    expect(shell.recovery.none.text.toLocaleLowerCase(locale)).toContain(named);
  });
});
