import { describe, expect, it, vi, beforeEach } from "vitest";
import { screen, fireEvent, waitFor } from "@testing-library/react";
import { renderWithIntl } from "../../_intl";
import { LoginOutcomeKind, type LoginOutcome } from "@/context/backoffice/user/domain/LoginOutcome";
import type { LoginCredentials } from "@/context/backoffice/user/domain/LoginCredentials";

const push = vi.fn();
vi.mock("next/navigation", () => ({
  useRouter: () => ({ push: (...args: unknown[]) => push(...args), replace: vi.fn() }),
}));

const login = vi.fn();
vi.mock("@/context/shared/access/application/useSession", () => ({
  useSession: () => ({ login: (...args: unknown[]) => login(...args), status: "unauthenticated" }),
}));

// One outcome per call, in order: the first answers the password, the next ones the code.
const outcomes: LoginOutcome[] = [];
const repoLogin = vi.fn(
  async (_credentials: LoginCredentials): Promise<LoginOutcome> =>
    outcomes.shift() ?? { kind: LoginOutcomeKind.INVALID_CREDENTIALS },
);
vi.mock("@/context/shared/dependency-injection/infrastructure/Container", () => ({
  container: { get: () => ({ login: (credentials: LoginCredentials) => repoLogin(credentials) }) },
}));

import { LoginForm } from "@/app/(auth)/_components/LoginForm";
import { SIGNED_IN_SESSION } from "./_session";

const EMAIL = "admin@erpify.test";
const PASSWORD = "correct-horse-battery";

function signIn(): void {
  fireEvent.change(screen.getByTestId("login-form__email"), { target: { value: EMAIL } });
  fireEvent.change(screen.getByTestId("login-form__password"), { target: { value: PASSWORD } });
  fireEvent.click(screen.getByTestId("login-form__submit"));
}

async function enterCode(code: string): Promise<void> {
  fireEvent.change(await screen.findByTestId("login-form__code"), { target: { value: code } });
  fireEvent.click(screen.getByTestId("login-form__code-submit"));
}

beforeEach(() => {
  push.mockClear();
  login.mockReset();
  login.mockResolvedValue(SIGNED_IN_SESSION);
  repoLogin.mockClear();
  outcomes.length = 0;
  window.history.replaceState({}, "", "/login");
});

describe("LoginForm — the second step", () => {
  it("asks for a code after a correct password and repeats the SAME credentials with it", async () => {
    outcomes.push(
      { kind: LoginOutcomeKind.SECOND_FACTOR_REQUIRED },
      { kind: LoginOutcomeKind.AUTHENTICATED },
    );
    renderWithIntl(<LoginForm />);

    signIn();
    const code = await screen.findByTestId("login-form__code");

    // The step replaces the credential form and takes the focus: it is the only thing left to do.
    expect(screen.queryByTestId("login-form__password")).not.toBeInTheDocument();
    expect(code).toHaveFocus();
    expect(code).toHaveAttribute("autocomplete", "one-time-code");
    expect(code).toHaveAttribute("spellcheck", "false");
    expect(login).not.toHaveBeenCalled();

    await enterCode("123456");

    await waitFor(() => expect(push).toHaveBeenCalledWith("/backoffice"));
    expect(repoLogin).toHaveBeenNthCalledWith(1, { email: EMAIL, password: PASSWORD });
    expect(repoLogin).toHaveBeenNthCalledWith(2, {
      email: EMAIL,
      password: PASSWORD,
      code: "123456",
    });
    expect(login).toHaveBeenCalledTimes(1);
  });

  it("accepts a recovery code in the same field", async () => {
    outcomes.push(
      { kind: LoginOutcomeKind.SECOND_FACTOR_REQUIRED },
      { kind: LoginOutcomeKind.AUTHENTICATED },
    );
    renderWithIntl(<LoginForm />);
    signIn();

    await enterCode("7KQ2-M9XH-4TVA");

    await waitFor(() =>
      expect(repoLogin).toHaveBeenLastCalledWith({
        email: EMAIL,
        password: PASSWORD,
        code: "7KQ2-M9XH-4TVA",
      }),
    );
  });

  it("keeps the step and says the code was refused, without blaming the password", async () => {
    outcomes.push(
      { kind: LoginOutcomeKind.SECOND_FACTOR_REQUIRED },
      { kind: LoginOutcomeKind.INVALID_CREDENTIALS },
      { kind: LoginOutcomeKind.AUTHENTICATED },
    );
    renderWithIntl(<LoginForm />);
    signIn();

    await enterCode("000000");

    expect(await screen.findByTestId("login-form__code-refused")).toHaveAttribute("role", "alert");
    expect(screen.queryByTestId("login-form__error")).not.toBeInTheDocument();
    expect(push).not.toHaveBeenCalled();

    // The refusal stays until the next try, which still carries the credential held in memory.
    await enterCode("654321");
    await waitFor(() => expect(push).toHaveBeenCalledWith("/backoffice"));
    expect(repoLogin).toHaveBeenLastCalledWith({
      email: EMAIL,
      password: PASSWORD,
      code: "654321",
    });
  });

  it("refuses to send an empty code", async () => {
    outcomes.push({ kind: LoginOutcomeKind.SECOND_FACTOR_REQUIRED });
    renderWithIntl(<LoginForm />);
    signIn();

    await enterCode("");

    expect(
      await screen.findByText(/Enter the code from your authenticator app/),
    ).toBeInTheDocument();
    expect(repoLogin).toHaveBeenCalledTimes(1);
  });

  it("starting over returns to an empty password and forgets the credential", async () => {
    outcomes.push(
      { kind: LoginOutcomeKind.SECOND_FACTOR_REQUIRED },
      { kind: LoginOutcomeKind.INVALID_CREDENTIALS },
    );
    renderWithIntl(<LoginForm />);
    signIn();

    fireEvent.click(await screen.findByTestId("login-form__code-cancel"));

    const password = await screen.findByTestId("login-form__password");
    expect(password).toHaveValue("");
    expect(screen.getByTestId("login-form__email")).toHaveValue(EMAIL);
  });

  it("shows the access wall when the account is suspended between the two steps", async () => {
    outcomes.push(
      { kind: LoginOutcomeKind.SECOND_FACTOR_REQUIRED },
      { kind: LoginOutcomeKind.SUSPENDED },
    );
    renderWithIntl(<LoginForm />);
    signIn();

    await enterCode("123456");

    await waitFor(() =>
      expect(screen.queryByTestId("login-form__second-step")).not.toBeInTheDocument(),
    );
    expect(screen.queryByTestId("login-form")).not.toBeInTheDocument();
  });

  it("keeps the step with a retryable error when the request fails", async () => {
    outcomes.push({ kind: LoginOutcomeKind.SECOND_FACTOR_REQUIRED });
    renderWithIntl(<LoginForm />);
    signIn();
    await screen.findByTestId("login-form__code");
    repoLogin.mockRejectedValueOnce(new Error("network down"));

    await enterCode("123456");

    expect(await screen.findByTestId("login-form__second-step-error")).toBeInTheDocument();
    expect(screen.getByTestId("login-form__code")).toBeInTheDocument();
  });

  it("never writes the credential to storage", async () => {
    const setItem = vi.spyOn(Storage.prototype, "setItem");
    outcomes.push({ kind: LoginOutcomeKind.SECOND_FACTOR_REQUIRED });
    renderWithIntl(<LoginForm />);
    signIn();
    await enterCode("123456");
    await screen.findByTestId("login-form__code-refused");

    for (const [, value] of setItem.mock.calls) {
      expect(String(value)).not.toContain(PASSWORD);
      expect(String(value)).not.toContain("123456");
    }
    setItem.mockRestore();
  });
});

describe("LoginForm — after the second step answers", () => {
  it("empties the code field after a refusal, so a spent code is never resent", async () => {
    outcomes.push({ kind: LoginOutcomeKind.SECOND_FACTOR_REQUIRED });
    renderWithIntl(<LoginForm />);
    signIn();

    await enterCode("000000");

    await screen.findByTestId("login-form__code-refused");
    expect(screen.getByTestId("login-form__code")).toHaveValue("");
  });

  it("says to wait when the code budget is spent", async () => {
    outcomes.push(
      { kind: LoginOutcomeKind.SECOND_FACTOR_REQUIRED },
      { kind: LoginOutcomeKind.RATE_LIMITED },
    );
    renderWithIntl(<LoginForm />);
    signIn();

    await enterCode("123456");

    expect(await screen.findByTestId("login-form__code-rate-limited")).toHaveAttribute(
      "role",
      "alert",
    );
    expect(screen.queryByTestId("login-form__code-refused")).not.toBeInTheDocument();
    expect(screen.getByTestId("login-form__code")).toHaveValue("");
  });

  it("never posts an accepted sign-in again when the probe after it fails: it only probes again", async () => {
    outcomes.push(
      { kind: LoginOutcomeKind.SECOND_FACTOR_REQUIRED },
      { kind: LoginOutcomeKind.AUTHENTICATED },
    );
    login.mockResolvedValueOnce(null);
    renderWithIntl(<LoginForm />);
    signIn();

    await enterCode("123456");

    fireEvent.click(await screen.findByTestId("login-form__continue"));
    await waitFor(() => expect(push).toHaveBeenCalledWith("/backoffice"));
    expect(repoLogin).toHaveBeenCalledTimes(2);
    expect(login).toHaveBeenCalledTimes(2);
  });

  it("drops the password from the form's own state on entering the step", async () => {
    outcomes.push({ kind: LoginOutcomeKind.SECOND_FACTOR_REQUIRED });
    renderWithIntl(<LoginForm />);
    signIn();
    await screen.findByTestId("login-form__code");

    fireEvent.click(screen.getByTestId("login-form__code-cancel"));

    expect(await screen.findByTestId("login-form__password")).toHaveValue("");
  });
});
