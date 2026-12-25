import { beforeEach, describe, expect, it, vi } from "vitest";
import { fireEvent, screen } from "@testing-library/react";

const ports = vi.hoisted(() => ({
  me: vi.fn(),
  enrol: vi.fn(),
  confirm: vi.fn(),
  read: vi.fn(),
  mint: vi.fn(),
}));
vi.mock("@/context/shared/dependency-injection/infrastructure/Container", () => ({
  container: { get: () => ports },
}));
vi.mock("@/context/shared/notification/infrastructure/Toast", () => ({
  toastNotifier: { success: vi.fn(), error: vi.fn(), info: vi.fn(), warning: vi.fn() },
}));

import { RecoveryEnrolmentGate } from "@/app/backoffice/_components/RecoveryEnrolmentGate";
import { RecoverySecretPanel } from "@/app/backoffice/profile/_components/RecoverySecretPanel";
import { SecondFactorPanel } from "@/app/backoffice/profile/_components/SecondFactorPanel";
import { UserSecondFactorControl } from "@/app/backoffice/users/_components/UserSecondFactorControl";
import { User } from "@/context/backoffice/user/domain/User";
import type { Identity } from "@/context/shared/access/domain/Identity";
import { Permission } from "@/context/shared/access/domain/Permission";
import { Role } from "@/context/shared/access/domain/Role";
import { SecondFactorActivationUnreadable } from "@/context/shared/access/domain/SecondFactor";
import { UserStatus } from "@/context/shared/access/domain/UserStatus";
import { AuthProvider } from "@/context/shared/access/infrastructure/ui/AuthProvider";
import { RecoveryReadinessContext } from "@/context/shared/access/infrastructure/ui/RecoveryReadinessProvider";
import { HttpError } from "@/context/shared/http-client/domain/HttpError";
import { Locale } from "@/context/shared/i18n/domain/Locale";
import { CATALOGUES } from "@/context/shared/i18n/infrastructure/catalogues";
import { renderWithIntl } from "../../_intl";

const ME: Identity = {
  id: "0190ffff-aaaa-7bbb-8ccc-0d1e2f3a4b5c",
  email: "me@erpify.test",
  status: UserStatus.ACTIVE,
  roles: [Role.ADMIN],
  permissions: Object.values(Permission),
  secondFactorEnabled: false,
};
const NO_SECRET = { exists: false, live: false, mintedAt: null, expiresAt: null };
const LIVE_SECRET = {
  exists: true,
  live: true,
  mintedAt: "2026-08-01T09:00:00.000Z",
  expiresAt: "2036-08-01T09:00:00.000Z",
};

function refusal(type: string): HttpError {
  return new HttpError({
    type,
    title: type,
    status: 409,
    instance: "0190ffff-aaaa-7bbb-8ccc-0d1e2f3a4b60",
    "correlation-id": "0190ffff-aaaa-7bbb-8ccc-0d1e2f3a4b61",
  });
}

function type(testId: string, value: string): void {
  fireEvent.change(screen.getByTestId(testId), { target: { value } });
}

async function confirmASetup(): Promise<void> {
  fireEvent.click(await screen.findByTestId("second-factor__enable"));
  await screen.findByTestId("second-factor__enrol-password");
  type("second-factor__enrol-password", "correct-horse-battery");
  fireEvent.click(screen.getByTestId("second-factor__enrol-confirm"));
  await screen.findByTestId("second-factor__confirm-code");
  type("second-factor__confirm-code", "123456");
  fireEvent.click(screen.getByTestId("second-factor__confirm-submit"));
}

beforeEach(() => {
  vi.clearAllMocks();
  ports.me.mockResolvedValue(ME);
  ports.enrol.mockResolvedValue({
    secret: "JBSWY3DPEHPK3PXP",
    provisioningUri: "otpauth://totp/x",
  });
  ports.read.mockResolvedValue(NO_SECRET);
});

/**
 * Copy that tells a person to use a control is a promise about the same screen, or about the one it names.
 * Each case reaches the state that shows the sentence and finds the control by its translated name.
 */
describe.each([
  {
    locale: Locale.EN,
    signOut: "Sign out",
    newCodes: "Generate new recovery codes",
    setUp: "Set up two-step verification",
    turnOff: "Turn off two-step verification",
    revoke: "Revoke recovery secret",
  },
  {
    locale: Locale.ES,
    signOut: "Cerrar sesión",
    newCodes: "Generar códigos de recuperación nuevos",
    setUp: "Configurar la verificación en dos pasos",
    turnOff: "Desactivar la verificación en dos pasos",
    revoke: "Revocar el secreto de recuperación",
  },
])("a control the copy names is on screen ($locale)", (names) => {
  const { profile, users } = CATALOGUES[names.locale];
  const button = (name: string) => screen.findByRole("button", { name });

  it("a forgotten password at the enrolment wall: the sign-out", async () => {
    const onSignOut = vi.fn();
    renderWithIntl(
      <AuthProvider>
        <RecoveryReadinessContext.Provider
          value={{ readiness: { kind: "not-live", reason: "none" }, publish: vi.fn() }}
        >
          <RecoveryEnrolmentGate onSignOut={onSignOut} signingOut={false}>
            <p>Section</p>
          </RecoveryEnrolmentGate>
        </RecoveryReadinessContext.Provider>
      </AuthProvider>,
      names.locale,
    );

    expect(await screen.findByText(profile.enrolment.forgotten)).toBeVisible();
    fireEvent.click(await button(names.signOut));
    expect(onSignOut).toHaveBeenCalledTimes(1);
  });

  it("codes that could not be shown: the button that issues new ones", async () => {
    ports.confirm.mockRejectedValue(new SecondFactorActivationUnreadable());
    renderWithIntl(
      <AuthProvider>
        <SecondFactorPanel />
      </AuthProvider>,
      names.locale,
    );
    await confirmASetup();

    expect(await screen.findByText(profile.factor.unreadable)).toBeVisible();
    expect(await button(names.newCodes)).toBeEnabled();
  });

  it("a setup that closed: the button that starts another", async () => {
    ports.confirm.mockRejectedValue(refusal("second-factor-not-enrolled"));
    renderWithIntl(
      <AuthProvider>
        <SecondFactorPanel />
      </AuthProvider>,
      names.locale,
    );
    await confirmASetup();

    expect(await screen.findByText(profile.factor.closed)).toBeVisible();
    expect(await button(names.setUp)).toBeEnabled();
  });

  it("one's own second factor on the users page: the profile's button that turns it off", async () => {
    ports.me.mockResolvedValue({ ...ME, secondFactorEnabled: true });
    const self = User.fromPrimitives({
      id: ME.id,
      email: ME.email,
      status: UserStatus.ACTIVE,
      roles: [Role.ADMIN],
      createdAt: "2026-01-01T00:00:00+00:00",
      updatedAt: "2026-01-01T00:00:00+00:00",
      secondFactorEnabled: true,
    });
    renderWithIntl(
      <AuthProvider>
        <UserSecondFactorControl user={self} onChanged={vi.fn()} />
        <SecondFactorPanel />
      </AuthProvider>,
      names.locale,
    );

    expect(await screen.findByText(users.factor.self)).toBeVisible();
    expect(await button(names.turnOff)).toBeEnabled();
  });

  it("a live secret, to replace it: the button that revokes it", async () => {
    ports.read.mockResolvedValue(LIVE_SECRET);
    renderWithIntl(<RecoverySecretPanel />, names.locale);

    expect(await screen.findByText(profile.secret.live)).toBeVisible();
    expect(await button(names.revoke)).toBeEnabled();
  });

  it("a second secret refused because one exists: the button that revokes it", async () => {
    ports.read.mockResolvedValueOnce(NO_SECRET).mockResolvedValue(LIVE_SECRET);
    ports.mint.mockRejectedValue(refusal("recovery-secret-already-exists"));
    renderWithIntl(<RecoverySecretPanel />, names.locale);
    await screen.findByTestId("mint-recovery-secret");
    type("mint-recovery-secret__current-password", "correct-horse-battery");
    fireEvent.submit(screen.getByTestId("mint-recovery-secret"));

    expect(await screen.findByText(profile.secret.exists)).toBeVisible();
    expect(await button(names.revoke)).toBeEnabled();
  });
});
