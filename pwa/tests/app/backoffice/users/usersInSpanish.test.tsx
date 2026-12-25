import type { ReactElement } from "react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { cleanup, fireEvent, screen, waitFor, within } from "@testing-library/react";

const repo = vi.hoisted(() => ({ me: vi.fn(), run: vi.fn() }));
vi.mock("@/context/shared/dependency-injection/infrastructure/Container", () => ({
  container: { get: () => repo },
}));
vi.mock("next/navigation", () => ({
  useRouter: () => ({ push: vi.fn() }),
  usePathname: () => "/backoffice/users",
}));

import { InviteUserForm } from "@/app/backoffice/users/_components/InviteUserForm";
import { UserEraseControl } from "@/app/backoffice/users/_components/UserEraseControl";
import { UserRolesControl } from "@/app/backoffice/users/_components/UserRolesControl";
import { UserSecondFactorControl } from "@/app/backoffice/users/_components/UserSecondFactorControl";
import { UserStatusControl } from "@/app/backoffice/users/_components/UserStatusControl";
import { User, type UserPrimitives } from "@/context/backoffice/user/domain/User";
import { Permission } from "@/context/shared/access/domain/Permission";
import { Role } from "@/context/shared/access/domain/Role";
import { UserStatus } from "@/context/shared/access/domain/UserStatus";
import { AuthProvider } from "@/context/shared/access/infrastructure/ui/AuthProvider";
import { Locale } from "@/context/shared/i18n/domain/Locale";
import { renderWithIntl } from "../../../_intl";
import { misdeclaredWords } from "../../../_spokenLanguage";

const EMAIL = "mallory@erpify.test";
const MEMBER_DATA: UserPrimitives = {
  id: "0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5c",
  email: EMAIL,
  status: UserStatus.ACTIVE,
  roles: [Role.VIEWER],
  createdAt: "2026-01-01T00:00:00+00:00",
  updatedAt: "2026-01-02T00:00:00+00:00",
};
const MEMBER = User.fromPrimitives(MEMBER_DATA);

function renderInSpanish(control: ReactElement): void {
  renderWithIntl(<AuthProvider>{control}</AuthProvider>, Locale.ES);
}

/** The administrative acts whose consequence a person agrees to before typing their password. */
describe("the administrative acts over a user, in Spanish", () => {
  beforeEach(() => {
    vi.clearAllMocks();
    document.documentElement.lang = Locale.ES;
    repo.me.mockResolvedValue({
      id: "0190ffff-aaaa-7bbb-8ccc-0d1e2f3a4b5c",
      email: "admin@erpify.test",
      status: UserStatus.ACTIVE,
      roles: [Role.ADMIN],
      permissions: Object.values(Permission),
    });
  });

  // Whatever a case leaves open is read whole: no word of it may be in a language it does not declare.
  afterEach(() => {
    const misdeclared = misdeclaredWords([EMAIL]);
    document.documentElement.removeAttribute("lang");
    cleanup();
    expect(misdeclared).toEqual([]);
  });

  it("states what an erasure destroys, and asks for the address before the password", async () => {
    renderInSpanish(<UserEraseControl user={MEMBER} />);
    fireEvent.click(await screen.findByRole("button", { name: "Suprimir (RGPD) a este usuario" }));

    const dialog = await screen.findByRole("dialog", { name: "Suprimir esta identidad" });
    expect(dialog).toHaveAccessibleDescription(
      `Esto suprime a ${EMAIL} de forma permanente y desvincula de su identidad todos los registros de auditoría de sus acciones. Esta acción no se puede deshacer.`,
    );
    const confirm = within(dialog).getByRole("button", { name: "Continuar con la supresión" });
    expect(confirm).toBeDisabled();
    fireEvent.change(within(dialog).getByLabelText(`Escribe ${EMAIL} para confirmar.`), {
      target: { value: EMAIL },
    });
    fireEvent.click(confirm);

    expect(
      await screen.findByRole("dialog", { name: "Confirma con tu contraseña" }),
    ).toHaveAccessibleDescription(
      `Introduce tu contraseña para suprimir a ${EMAIL} de forma permanente. Esta acción no se puede deshacer.`,
    );
  });

  it("offers each transition under its own name and words", async () => {
    renderInSpanish(<UserStatusControl user={MEMBER} onChanged={vi.fn()} />);
    const select = await screen.findByRole("combobox", { name: "Cambio de estado" });
    expect(
      within(select)
        .getAllByRole("option")
        .map((option) => option.textContent),
    ).toEqual(["Suspender", "Desactivar"]);
    fireEvent.change(select, { target: { value: UserStatus.DEACTIVATED } });
    fireEvent.click(screen.getByRole("button", { name: "Cambiar estado" }));

    expect(
      await screen.findByRole("dialog", { name: "Desactivar a este miembro" }),
    ).toHaveAccessibleDescription(
      `Introduce tu contraseña para desactivar a ${EMAIL}. Esta acción no se puede deshacer desde aquí.`,
    );
  });

  it("says a role change replaces the whole set, and names the roles", async () => {
    renderInSpanish(<UserRolesControl user={MEMBER} onChanged={vi.fn()} />);

    expect(await screen.findByLabelText("Lector")).toBeChecked();
    fireEvent.click(screen.getByLabelText("Administrador"));
    fireEvent.click(screen.getByRole("button", { name: "Cambiar roles" }));

    expect(
      await screen.findByRole("dialog", { name: "Confirma el cambio de roles" }),
    ).toHaveAccessibleDescription(
      `Al guardar se sustituye todo el conjunto de roles de ${EMAIL} y se cierra su sesión en todos los dispositivos. Introduce tu contraseña para confirmar.`,
    );
  });

  it("words a rule the invitation breaks in Spanish, on the field it belongs to", async () => {
    renderInSpanish(<InviteUserForm />);
    fireEvent.click(await screen.findByRole("button", { name: "Enviar invitación" }));

    const email = screen.getByRole("textbox", { name: /^Correo electrónico/ });
    await waitFor(() => expect(email).toBeInvalid());
    expect(document.querySelector('[lang="en"]')).toBeNull();
    expect(screen.getByTestId("invite-user-form__roles-error")).toHaveTextContent(
      "Selecciona al menos un rol.",
    );
  });

  it("says what a second-factor reset costs the member", async () => {
    const member = User.fromPrimitives({ ...MEMBER_DATA, secondFactorEnabled: true });
    renderInSpanish(<UserSecondFactorControl user={member} onChanged={vi.fn()} />);

    fireEvent.click(await screen.findByRole("button", { name: "Restablecer segundo factor" }));

    expect(
      await screen.findByRole("dialog", { name: "Restablecer el segundo factor de este miembro" }),
    ).toHaveAccessibleDescription(
      `Introduce tu contraseña para restablecer el segundo factor de ${EMAIL}. Sus códigos de recuperación dejan de funcionar y se cierran todas las sesiones que tenga abiertas.`,
    );
  });
});
