import { describe, expect, it, vi, beforeEach } from "vitest";
import { cleanup, screen, fireEvent, waitFor } from "@testing-library/react";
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

  it("tells whoever ran out of attempts to wait, and keeps the link", async () => {
    outcome = { kind: AcceptInvitationOutcomeKind.RATE_LIMITED };
    renderWithIntl(<TokenActionScreen />);
    submitWithPassword("a-strong-password");

    expect(await screen.findByTestId("accept-invitation-form__rate-limited")).toHaveTextContent(
      "Your invitation is still valid",
    );
    expect(screen.queryByTestId("access-wall--invalid-link")).not.toBeInTheDocument();
    expect(screen.getByTestId("accept-invitation-form")).toBeInTheDocument();
  });

  it("tells somebody who belongs already to sign in", async () => {
    outcome = { kind: AcceptInvitationOutcomeKind.ALREADY_MEMBER };
    renderWithIntl(<TokenActionScreen />);
    submitWithPassword("a-strong-password");

    expect(await screen.findByTestId("access-wall--already-member")).toBeInTheDocument();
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
  it("says that it was accepted when the session cannot be confirmed, and asks for it again", async () => {
    // The link is spent: the form again would only be refused, and a CTA into the ERP would bounce.
    login.mockResolvedValueOnce(null);
    renderWithIntl(<TokenActionScreen />);
    submitWithPassword("a-strong-password");

    expect(await screen.findByTestId("accept-invitation__unconfirmed")).toHaveTextContent(
      "Do not use the link again",
    );
    // Asking again may go on failing, and the link is spent.
    expect(screen.getByRole("link", { name: "Sign in" })).toHaveAttribute("href", "/login");
    expect(screen.queryByTestId("accept-invitation__success")).not.toBeInTheDocument();
    expect(screen.queryByTestId("accept-invitation-form")).not.toBeInTheDocument();

    fireEvent.click(screen.getByTestId("accept-invitation__continue"));
    expect(await screen.findByTestId("accept-invitation__success")).toBeInTheDocument();
    expect(repoAccept).toHaveBeenCalledTimes(1);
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

  it("lets the reader say so first, asking the API nothing, and go back", async () => {
    renderWithIntl(<TokenActionScreen />);
    // The page announces itself on arrival, so nothing takes the focus from it.
    expect(screen.getByTestId("accept-invitation-form__password")).not.toHaveFocus();
    fireEvent.change(screen.getByTestId("accept-invitation-form__password"), {
      target: { value: "typed-before-leaving" },
    });
    fireEvent.click(screen.getByTestId("accept-invitation-form__have-account"));

    expect(repoAccept).not.toHaveBeenCalled();
    // Nobody confirmed that there is one, so the screen does not say that there is.
    expect(screen.getByRole("heading", { level: 1 })).toHaveTextContent("Use your ERPify account");
    fireEvent.click(screen.getByTestId("accept-with-account-form__no-account"));
    expect(screen.getByTestId("accept-invitation-form__password")).toHaveFocus();
    expect(screen.getByTestId("accept-invitation-form__password")).toHaveValue("");
  });

  it("offers no way back to a new account once the API said that there is one", async () => {
    await reachTheAccountForm();

    expect(screen.queryByTestId("accept-with-account-form__no-account")).not.toBeInTheDocument();
  });

  // Where the way out through the reset ends: the page opened again, which starts over and sends what is typed in it.
  it("points to the reset, and starts over when the link is opened again", async () => {
    await reachTheAccountForm();
    expect(screen.getByTestId("accept-with-account-form__forgot-password")).toHaveAttribute(
      "href",
      "/forgot-password",
    );
    cleanup();

    window.history.replaceState(null, "", `/accept-invitation?token=${TOKEN}`);
    renderWithIntl(<TokenActionScreen />);
    fireEvent.click(screen.getByTestId("accept-invitation-form__have-account"));
    sendTheirPassword("another-they-have");

    expect(await screen.findByTestId("accept-invitation__success")).toBeInTheDocument();
    expect(repoAccept.mock.calls).toEqual([
      [{ token: TOKEN, currentPassword: "another-they-have", code: undefined }],
    ]);
  });

  it("points to the mail for which organization it is, in both forms", async () => {
    renderWithIntl(<TokenActionScreen />);
    const inTheMail = "The invitation email says which organization it is";

    expect(screen.getByTestId("accept-invitation-form")).toHaveTextContent(inTheMail);
    fireEvent.click(screen.getByTestId("accept-invitation-form__have-account"));
    expect(screen.getByTestId("accept-with-account-form")).toHaveTextContent(inTheMail);
  });

  it("says that it was accepted when the session cannot be confirmed", async () => {
    await reachTheAccountForm();
    login.mockResolvedValueOnce(null);
    sendTheirPassword();

    expect(await screen.findByTestId("accept-invitation__unconfirmed")).toBeInTheDocument();
    expect(screen.queryByTestId("accept-with-account-form")).not.toBeInTheDocument();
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
    [AcceptInvitationOutcomeKind.ALREADY_MEMBER, "access-wall--already-member"],
    [AcceptInvitationOutcomeKind.RATE_LIMITED, "accept-with-account-form__rate-limited"],
  ] as const)("answers %s with %s", async (kind, testId) => {
    await reachTheAccountForm();
    repoAccept.mockResolvedValueOnce({ kind });
    sendTheirPassword();

    expect(await screen.findByTestId(testId)).toBeInTheDocument();
  });

  it("says that the request failed when it did, at the password and at the code, and lets it be repeated", async () => {
    await reachTheAccountForm();
    repoAccept.mockRejectedValueOnce(new Error("network down"));
    sendTheirPassword();
    expect(await screen.findByTestId("accept-with-account-form__error")).toBeInTheDocument();

    repoAccept.mockResolvedValueOnce({ kind: CODE_NEEDED });
    sendTheirPassword();
    await screen.findByTestId("accept-with-account-form__second-step");
    repoAccept.mockRejectedValueOnce(new Error("network down"));
    type("accept-with-account-form__code", "111111");
    fireEvent.click(screen.getByTestId("accept-with-account-form__code-submit"));
    expect(await screen.findByRole("alert")).toHaveTextContent("Something went wrong");
    expect(screen.queryByTestId("accept-with-account-form__code-refused")).not.toBeInTheDocument();
  });

  it("says that the request failed when the answer is not one its form can be given", async () => {
    repoAccept.mockResolvedValueOnce({ kind: CREDENTIAL_REFUSED });
    renderWithIntl(<TokenActionScreen />);
    submitWithPassword("a-strong-password");
    expect(await screen.findByTestId("accept-invitation-form__error")).toBeInTheDocument();
    cleanup();

    window.history.replaceState(null, "", `/accept-invitation?token=${TOKEN}`);
    await reachTheAccountForm();
    repoAccept.mockResolvedValueOnce({
      kind: AcceptInvitationOutcomeKind.VALIDATION_ERROR,
      violations: [],
    });
    sendTheirPassword();
    expect(await screen.findByTestId("accept-with-account-form__error")).toBeInTheDocument();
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
