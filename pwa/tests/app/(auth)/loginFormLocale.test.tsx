import { beforeEach, describe, expect, it, vi } from "vitest";
import { fireEvent, screen, waitFor } from "@testing-library/react";
import { renderWithIntl } from "../../_intl";
import { LoginOutcomeKind, type LoginOutcome } from "@/context/backoffice/user/domain/LoginOutcome";
import { LoginSchema } from "@/context/backoffice/user/application/schemas/auth/LoginSchema";
import { Locale } from "@/context/shared/i18n/domain/Locale";
import { Routes } from "@/context/shared/routing/domain/Routes";

const push = vi.fn();
vi.mock("next/navigation", () => ({
  useRouter: () => ({ push: (...args: unknown[]) => push(...args) }),
}));

const login = vi.fn();
vi.mock("@/context/shared/access/application/useSession", () => ({
  useSession: () => ({ login: (...args: unknown[]) => login(...args), status: "unauthenticated" }),
}));

let outcome: LoginOutcome = { kind: LoginOutcomeKind.AUTHENTICATED };
vi.mock("@/context/shared/dependency-injection/infrastructure/Container", () => ({
  container: { get: () => ({ login: async () => outcome }) },
}));

const toastSuccess = vi.fn();
vi.mock("@/context/shared/notification/infrastructure/Toast", () => ({
  toastNotifier: { success: (...args: unknown[]) => toastSuccess(...args) },
}));

import { LoginForm } from "@/app/(auth)/_components/LoginForm";
import { SIGNED_IN_SESSION } from "./_session";

const OVERLONG_EMAIL = `${"a".repeat(250)}@b.com`;

function submit(email: string, password: string): void {
  fireEvent.change(screen.getByTestId("login-form__email"), { target: { value: email } });
  fireEvent.change(screen.getByTestId("login-form__password"), { target: { value: password } });
  fireEvent.click(screen.getByTestId("login-form__submit"));
}

beforeEach(() => {
  push.mockClear();
  toastSuccess.mockClear();
  login.mockReset();
  login.mockResolvedValue(SIGNED_IN_SESSION);
  outcome = { kind: LoginOutcomeKind.AUTHENTICATED };
  window.history.replaceState({}, "", "/login");
});

describe("LoginForm — Spanish", () => {
  it("renders the sign-in screen from the Spanish catalogue", () => {
    renderWithIntl(<LoginForm />, Locale.ES);

    expect(screen.getByRole("heading", { level: 1 })).toHaveTextContent("Iniciar sesión");
    expect(screen.getByLabelText(/^Correo electrónico/)).toBe(
      screen.getByTestId("login-form__email"),
    );
    expect(screen.getByLabelText(/^Contraseña/)).toBe(screen.getByTestId("login-form__password"));
    expect(screen.getByTestId("login-form__submit")).toHaveTextContent("Iniciar sesión");
  });

  it("keeps the two ways back in reachable under their Spanish names", () => {
    renderWithIntl(<LoginForm />, Locale.ES);

    expect(screen.getByRole("link", { name: "¿Has olvidado tu contraseña?" })).toHaveAttribute(
      "href",
      Routes.FORGOT_PASSWORD,
    );
    expect(screen.getByRole("link", { name: "Usar un secreto de recuperación" })).toHaveAttribute(
      "href",
      Routes.RECOVERY,
    );
  });

  it("names the recovery secret in the refusal, beside the link that reaches it", async () => {
    outcome = { kind: LoginOutcomeKind.INVALID_CREDENTIALS };
    renderWithIntl(<LoginForm />, Locale.ES);
    submit("a@b.com", "wrong-password");

    expect(await screen.findByTestId("login-form__error")).toHaveTextContent(
      "Correo electrónico o contraseña incorrectos. Si estás seguro de que son correctos, revisa tu correo, usa un secreto de recuperación o contacta con tu administrador.",
    );
    expect(screen.getByTestId("login-form__recovery-link")).toHaveAttribute(
      "href",
      Routes.RECOVERY,
    );
  });

  it.each([
    ["a missing email", "", "secret123", "El correo electrónico es obligatorio."],
    [
      "a malformed email",
      "not-an-email",
      "secret123",
      "Introduce una dirección de correo electrónico válida.",
    ],
    [
      "an overlong email",
      OVERLONG_EMAIL,
      "secret123",
      "El correo electrónico no puede superar los 255 caracteres.",
    ],
    ["a missing password", "a@b.com", "", "La contraseña es obligatoria."],
  ])("explains %s in Spanish", async (_case, email, password, message) => {
    renderWithIntl(<LoginForm />, Locale.ES);
    submit(email, password);

    expect(await screen.findByText(message)).toBeInTheDocument();
  });

  it("announces the sign-in in Spanish", async () => {
    renderWithIntl(<LoginForm />, Locale.ES);
    submit("a@b.com", "secret123");

    await waitFor(() => expect(toastSuccess).toHaveBeenCalledWith("Sesión iniciada"));
  });

  it("asks for the second step in Spanish", async () => {
    outcome = { kind: LoginOutcomeKind.SECOND_FACTOR_REQUIRED };
    renderWithIntl(<LoginForm />, Locale.ES);
    submit("a@b.com", "secret123");

    expect(await screen.findByTestId("login-form__code-submit")).toHaveTextContent(
      "Verificar e iniciar sesión",
    );
    expect(screen.getByTestId("login-form__code-cancel")).toHaveTextContent("Empezar de nuevo");
    expect(screen.getByTestId("login-form__second-step")).toHaveAccessibleDescription(
      /^Tu cuenta usa la verificación en dos pasos\./,
    );
  });

  it("offers only to continue, in Spanish, when the session could not be confirmed", async () => {
    login.mockResolvedValue(undefined);
    renderWithIntl(<LoginForm />, Locale.ES);
    submit("a@b.com", "secret123");

    expect(await screen.findByTestId("login-form__unconfirmed")).toHaveTextContent(
      "Has iniciado sesión, pero no hemos podido confirmarla. No vuelvas a iniciar sesión: continúa.",
    );
    expect(screen.getByRole("button", { name: "Continuar al back office" })).toHaveTextContent(
      "Continuar",
    );
  });
});

describe("LoginForm — English validation copy", () => {
  // The schema keeps its own English sentence per rule and the catalogue holds the one a person reads.
  // Rendering each rule's message and comparing it with the schema's is what stops the two drifting apart.
  it.each([
    ["a missing email", "", "secret123", "email"],
    ["a malformed email", "not-an-email", "secret123", "email"],
    ["an overlong email", OVERLONG_EMAIL, "secret123", "email"],
    ["a missing password", "a@b.com", "", "password"],
  ])("shows the schema's own sentence for %s", async (_case, email, password, field) => {
    const parsed = LoginSchema.safeParse({ email, password });
    const expected = parsed.error?.issues.find((issue) => issue.path[0] === field)?.message;
    expect(expected).toBeTruthy();

    renderWithIntl(<LoginForm />);
    submit(email, password);

    expect(await screen.findByText(expected as string)).toBeInTheDocument();
  });
});
