import type { ReactElement } from "react";
import { beforeEach, describe, expect, it, vi } from "vitest";
import { act, screen } from "@testing-library/react";

const router = { push: vi.fn(), replace: vi.fn(), refresh: vi.fn() };
vi.mock("next/navigation", () => ({
  useRouter: () => router,
  useSearchParams: () => new URLSearchParams(),
  usePathname: () => "/",
}));
vi.mock("@/context/shared/access/application/useSession", () => ({
  useSession: () => ({ login: vi.fn(), refresh: vi.fn(), status: "unauthenticated" }),
}));
vi.mock("@/context/shared/dependency-injection/infrastructure/Container", () => ({
  container: { get: () => ({ run: () => new Promise(() => {}) }) },
}));

import { AcceptWithAccountForm } from "@/app/(auth)/_components/AcceptWithAccountForm";
import { ForgotPasswordForm } from "@/app/(auth)/_components/ForgotPasswordForm";
import LoginPage from "@/app/(auth)/login/page";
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
    render: <LoginPage />,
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
    render: <LoginPage />,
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
  releaseDeparture();
  markRecoveryRedeemed();
});

describe.each(Object.values(Locale))("a step the copy names is reachable (%s)", (locale) => {
  it.each(STEPS)("from $surface", ({ render, name, href }) => {
    renderWithIntl(render, locale);

    expect(screen.getByRole("link", { name: name[locale] })).toHaveAttribute("href", href);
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
