import { describe, expect, it, vi, beforeEach } from "vitest";
import { screen, fireEvent, waitFor } from "@testing-library/react";
import { renderWithIntl } from "../../_intl";
import {
  AcceptInvitationOutcomeKind,
  type AcceptInvitationOutcome,
} from "@/context/backoffice/user/domain/AcceptInvitationOutcome";
import type { ProblemViolation } from "@/context/shared/error/domain/ProblemDetails";

// The mock reads the live jsdom URL so the on-mount query-string strip is
// observable: after it runs, useSearchParams no longer serves the token and
// only the screen's captured copy can drive the submit.
vi.mock("next/navigation", () => ({
  useSearchParams: () => new URLSearchParams(window.location.search),
  useRouter: () => ({ push: vi.fn(), replace: vi.fn(), refresh: vi.fn() }),
}));

const login = vi.fn();
vi.mock("@/context/shared/access/application/useSession", () => ({
  useSession: () => ({ login: (...args: unknown[]) => login(...args), status: "unauthenticated" }),
}));

vi.mock("@/context/shared/connectivity/infrastructure/useOnlineStatus", () => ({
  useOnlineStatus: () => true,
}));

// The accept port outcome is driven per-test via `outcome`; the screen resolves
// the repository from the (mocked) DI container.
let outcome: AcceptInvitationOutcome = { kind: AcceptInvitationOutcomeKind.ACCEPTED };
const repoAccept = vi.fn(async (_command: unknown): Promise<AcceptInvitationOutcome> => outcome);
vi.mock("@/context/shared/dependency-injection/infrastructure/Container", () => ({
  container: { get: () => ({ accept: (command: unknown) => repoAccept(command) }) },
}));

import { TokenActionScreen } from "@/app/(auth)/_components/TokenActionScreen";
import { SIGNED_IN_SESSION } from "./_session";

const TOKEN = "0190b1c2-d3e4-7f5a-8b6c-1d2e3f4a5b60.super-secret-verifier";

function submitWithPassword(password: string): void {
  fireEvent.change(screen.getByTestId("accept-invitation-form__password"), {
    target: { value: password },
  });
  fireEvent.click(screen.getByTestId("accept-invitation-form__submit"));
}

beforeEach(() => {
  login.mockReset();
  login.mockResolvedValue(SIGNED_IN_SESSION);
  repoAccept.mockClear();
  outcome = { kind: AcceptInvitationOutcomeKind.ACCEPTED };
  window.history.replaceState(null, "", `/accept-invitation?token=${TOKEN}`);
});

describe("TokenActionScreen — token gate", () => {
  it("shows the neutral invalid-link wall and no form when no token is present", () => {
    window.history.replaceState(null, "", "/accept-invitation");
    renderWithIntl(<TokenActionScreen />);

    expect(screen.getByTestId("access-wall--invalid-link")).toBeInTheDocument();
    expect(screen.queryByTestId("accept-invitation-form")).not.toBeInTheDocument();
  });

  it("renders the form for a present token without ever rendering the token itself", () => {
    renderWithIntl(<TokenActionScreen />);

    expect(screen.getByTestId("accept-invitation-form")).toBeInTheDocument();
    expect(screen.queryByDisplayValue(TOKEN)).not.toBeInTheDocument();
    expect(document.body.textContent ?? "").not.toContain(TOKEN);
  });

  it("strips the token from the URL on mount while the submit keeps sending it", async () => {
    renderWithIntl(<TokenActionScreen />);

    expect(window.location.search).toBe("");
    expect(window.location.pathname).toBe("/accept-invitation");
    expect(screen.getByTestId("accept-invitation-form")).toBeInTheDocument();

    submitWithPassword("a-strong-password");
    await waitFor(() =>
      expect(repoAccept).toHaveBeenCalledWith({ token: TOKEN, password: "a-strong-password" }),
    );
  });

  it("keeps the captured token across re-renders after the URL strip", async () => {
    repoAccept.mockRejectedValueOnce(new Error("network down"));
    renderWithIntl(<TokenActionScreen />);
    expect(window.location.search).toBe("");

    submitWithPassword("a-strong-password");
    expect(await screen.findByTestId("accept-invitation-form__error")).toBeInTheDocument();

    submitWithPassword("a-strong-password");
    await waitFor(() => expect(repoAccept).toHaveBeenCalledTimes(2));
    expect(repoAccept).toHaveBeenLastCalledWith({ token: TOKEN, password: "a-strong-password" });
  });
});

describe("TokenActionScreen — accept outcomes", () => {
  it("logs in and shows the success surface on a 204 accept", async () => {
    renderWithIntl(<TokenActionScreen />);
    submitWithPassword("a-strong-password");

    expect(await screen.findByTestId("accept-invitation__success")).toBeInTheDocument();
    expect(repoAccept).toHaveBeenCalledWith({ token: TOKEN, password: "a-strong-password" });
    expect(login).toHaveBeenCalledTimes(1);
    expect(screen.queryByTestId("accept-invitation-form")).not.toBeInTheDocument();
  });

  it("replaces the form with the invalid-link wall on a dead token", async () => {
    outcome = { kind: AcceptInvitationOutcomeKind.INVALID_LINK };
    renderWithIntl(<TokenActionScreen />);
    submitWithPassword("a-strong-password");

    expect(await screen.findByTestId("access-wall--invalid-link")).toBeInTheDocument();
    expect(screen.queryByTestId("accept-invitation-form")).not.toBeInTheDocument();
    expect(login).not.toHaveBeenCalled();
  });

  it("says the password is saved and the access suspended, without probing for a session", async () => {
    outcome = { kind: AcceptInvitationOutcomeKind.ACCEPTED_WITHOUT_ACCESS };
    renderWithIntl(<TokenActionScreen />);
    submitWithPassword("a-strong-password");

    expect(await screen.findByTestId("access-wall--password-set-suspended")).toBeInTheDocument();
    expect(screen.queryByTestId("accept-invitation-form")).not.toBeInTheDocument();
    expect(login).not.toHaveBeenCalled();
  });

  it("maps a server password violation onto the password field", async () => {
    const violations: ProblemViolation[] = [
      { field: "password", message: "La contraseña es demasiado débil.", code: "weak" },
    ];
    outcome = { kind: AcceptInvitationOutcomeKind.VALIDATION_ERROR, violations };
    renderWithIntl(<TokenActionScreen />);
    submitWithPassword("a-strong-password");

    expect(await screen.findByText("La contraseña es demasiado débil.")).toBeInTheDocument();
    expect(screen.getByTestId("accept-invitation-form")).toBeInTheDocument();
    expect(login).not.toHaveBeenCalled();
  });

  it("surfaces a neutral retryable error when the request throws (transport failure)", async () => {
    repoAccept.mockRejectedValueOnce(new Error("network down"));
    renderWithIntl(<TokenActionScreen />);
    submitWithPassword("a-strong-password");

    expect(await screen.findByTestId("accept-invitation-form__error")).toBeInTheDocument();
    expect(login).not.toHaveBeenCalled();
    expect(screen.getByTestId("accept-invitation-form")).toBeInTheDocument();
  });
});
describe("TokenActionScreen — the session probe decides whether the sign-in happened", () => {
  it("keeps the form and its retryable error when the probe cannot confirm the session", async () => {
    // The success surface offers a CTA into the ERP. Showing it on an unconfirmed probe hands
    // the user a door that bounces them, and hides the retry that would have worked.
    login.mockResolvedValue(null);
    renderWithIntl(<TokenActionScreen />);
    submitWithPassword("a-strong-password");

    expect(await screen.findByTestId("accept-invitation-form__error")).toBeInTheDocument();
    expect(screen.queryByTestId("accept-invitation__success")).not.toBeInTheDocument();
    expect(screen.getByTestId("accept-invitation-form")).toBeInTheDocument();
  });
});

describe("TokenActionScreen — the address has an account already", () => {
  const { ACCEPTED, EXISTING_ACCOUNT, CREDENTIAL_REFUSED, CODE_NEEDED } =
    AcceptInvitationOutcomeKind;

  function type(testId: string, value: string): void {
    fireEvent.change(screen.getByTestId(testId), { target: { value } });
  }

  async function reachTheAccountForm(): Promise<void> {
    repoAccept.mockResolvedValueOnce({ kind: EXISTING_ACCOUNT });
    renderWithIntl(<TokenActionScreen />);
    submitWithPassword("chosen-for-a-new-account");
    await screen.findByTestId("accept-with-account-form");
    repoAccept.mockClear();
  }

  function sendTheirPassword(password = "the-one-they-have"): void {
    type("accept-with-account-form__password", password);
    fireEvent.click(screen.getByTestId("accept-with-account-form__submit"));
  }

  it("asks for the password they have, keeping nothing of the one they chose", async () => {
    await reachTheAccountForm();

    expect(screen.queryByTestId("accept-invitation-form")).not.toBeInTheDocument();
    expect(screen.getByTestId("accept-with-account-form__password")).toHaveValue("");
    expect(login).not.toHaveBeenCalled();

    sendTheirPassword();
    expect(await screen.findByTestId("accept-invitation__success")).toBeInTheDocument();
    expect(repoAccept.mock.calls).toEqual([
      [{ token: TOKEN, currentPassword: "the-one-they-have", code: undefined }],
    ]);
  });

  it("says that a wrong password was wrong and that the link is still good", async () => {
    await reachTheAccountForm();
    repoAccept.mockResolvedValueOnce({ kind: CREDENTIAL_REFUSED });
    sendTheirPassword("not-theirs");

    expect(await screen.findByTestId("accept-with-account-form__wrong-password")).toHaveTextContent(
      "Your invitation is still valid",
    );
    expect(screen.getByTestId("accept-with-account-form__password")).toHaveValue("");
  });

  it("asks for a code only once the password was right, and repeats both together", async () => {
    await reachTheAccountForm();
    repoAccept.mockResolvedValueOnce({ kind: CODE_NEEDED });
    sendTheirPassword();
    await screen.findByTestId("accept-with-account-form__second-step");
    expect(screen.queryByTestId("accept-with-account-form__code-refused")).not.toBeInTheDocument();

    repoAccept.mockResolvedValueOnce({ kind: CODE_NEEDED });
    type("accept-with-account-form__code", "111111");
    fireEvent.click(screen.getByTestId("accept-with-account-form__code-submit"));
    expect(await screen.findByTestId("accept-with-account-form__code-refused")).toBeInTheDocument();

    repoAccept.mockResolvedValueOnce({ kind: ACCEPTED });
    type("accept-with-account-form__code", "222222");
    fireEvent.click(screen.getByTestId("accept-with-account-form__code-submit"));
    expect(await screen.findByTestId("accept-invitation__success")).toBeInTheDocument();
    expect(repoAccept).toHaveBeenLastCalledWith({
      token: TOKEN,
      currentPassword: "the-one-they-have",
      code: "222222",
    });
  });

  it("goes back to the password from the code, forgetting it", async () => {
    await reachTheAccountForm();
    repoAccept.mockResolvedValueOnce({ kind: CODE_NEEDED });
    sendTheirPassword();
    fireEvent.click(await screen.findByTestId("accept-with-account-form__code-cancel"));

    expect(screen.getByTestId("accept-with-account-form__password")).toHaveValue("");
  });

  it.each([
    [AcceptInvitationOutcomeKind.INVALID_LINK, "access-wall--invalid-link"],
    // Their password did not change, so the wall is not the one that says it was saved.
    [AcceptInvitationOutcomeKind.ACCEPTED_WITHOUT_ACCESS, "access-wall--suspended"],
    [AcceptInvitationOutcomeKind.RATE_LIMITED, "accept-with-account-form__rate-limited"],
  ] as const)("answers %s with %s", async (kind, testId) => {
    await reachTheAccountForm();
    repoAccept.mockResolvedValueOnce({ kind });
    sendTheirPassword();

    expect(await screen.findByTestId(testId)).toBeInTheDocument();
  });

  it("sends one request however many times Enter is pressed", async () => {
    await reachTheAccountForm();
    type("accept-with-account-form__password", "the-one-they-have");
    fireEvent.submit(screen.getByTestId("accept-with-account-form"));
    fireEvent.submit(screen.getByTestId("accept-with-account-form"));

    await screen.findByTestId("accept-invitation__success");
    expect(repoAccept).toHaveBeenCalledTimes(1);
  });
});
