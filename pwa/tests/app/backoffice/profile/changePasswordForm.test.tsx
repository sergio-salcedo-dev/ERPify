import { hasUnsavedWork } from "@/context/shared/navigation/application/unsavedWork";
import { answeredInSpanish } from "../../../_answeredInSpanish";
import { describe, it, expect, beforeEach, vi } from "vitest";
import { Component, type ReactNode } from "react";
import { screen, fireEvent, waitFor, within } from "@testing-library/react";
import { renderWithIntl } from "../../../_intl";
import { UNKNOWN_OUTCOMES } from "../../../_unknownOutcomes";
import { PasswordChange } from "@/context/shared/access/domain/IdentityRepository";
import { HttpError } from "@/context/shared/http-client/domain/HttpError";
import { HttpStatus } from "@/context/shared/http-client/domain/HttpStatus";
import type {
  ProblemDetails,
  ProblemViolation,
} from "@/context/shared/error/domain/ProblemDetails";

// The form resolves the IdentityRepository port from the DI container; mock that
// boundary so it drives a controllable fake port (no network).
const changePassword = vi.fn();
vi.mock("@/context/shared/dependency-injection/infrastructure/Container", () => ({
  container: {
    get: () => ({ changePassword: (...args: unknown[]) => changePassword(...args) }),
  },
}));

import { ChangePasswordForm } from "@/app/backoffice/profile/_components/ChangePasswordForm";

function problem(
  status: number,
  type: string,
  extra: Partial<ProblemDetails> = {},
): ProblemDetails {
  return {
    type,
    title: type,
    status,
    instance: "0190ffff-aaaa-7bbb-8ccc-0d1e2f3a4b5c",
    "correlation-id": "0190ffff-aaaa-7bbb-8ccc-0d1e2f3a4b5d",
    ...extra,
  };
}

function violations(...entries: ProblemViolation[]): ProblemViolation[] {
  return entries;
}

function fillAndSubmit(current = "old-password", next = "new-password-1"): void {
  fireEvent.change(screen.getByTestId("change-password-form__current-password"), {
    target: { value: current },
  });
  fireEvent.change(screen.getByTestId("change-password-form__new-password"), {
    target: { value: next },
  });
  fireEvent.click(screen.getByTestId("change-password-form__submit"));
}

/**
 * Stands in for the segment `error.tsx` boundary. Its only job here is to prove the form hands a non-HTTP
 * failure to a boundary at all — before, the rejection escaped into a promise nobody awaited and the user
 * saw the button do nothing.
 */
class CatchingBoundary extends Component<{ children: ReactNode }, { caught: Error | null }> {
  public state: { caught: Error | null } = { caught: null };

  public static getDerivedStateFromError(error: Error): { caught: Error } {
    return { caught: error };
  }

  public render(): ReactNode {
    return this.state.caught ? (
      <p data-testid="boundary">{this.state.caught.message}</p>
    ) : (
      this.props.children
    );
  }
}

beforeEach(() => {
  changePassword.mockReset();
});

describe("<ChangePasswordForm>", () => {
  it("tells the user to sign the other devices out before changing the password, and links there", () => {
    renderWithIntl(<ChangePasswordForm />);

    const hint = screen.getByTestId("change-password-form__evict-first-hint");
    expect(hint).toHaveTextContent(
      "Think someone else is signed in? Sign out other devices first in Active sessions, then change your password here.",
    );
    const link = within(hint).getByTestId("change-password-form__sessions-link");
    expect(link).toHaveTextContent("Active sessions");
    expect(link).toHaveAttribute("href", "/backoffice/profile/sessions");
    // Above the fields: the order is the advice, so the hint is read before anything is typed.
    const field = screen.getByTestId("change-password-form__current-password");
    expect(hint.compareDocumentPosition(field) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy();
  });

  it("tells a person suspended meanwhile that the device is signed out, and links to sign-in", async () => {
    changePassword.mockResolvedValue(PasswordChange.ACCESS_SUSPENDED);

    renderWithIntl(<ChangePasswordForm />);
    fillAndSubmit();

    const success = await screen.findByTestId("change-password-form__success");
    expect(within(success).getByRole("status")).toHaveTextContent(
      "Your access was suspended in the meantime, so this device is signed out.",
    );
    expect(within(success).getByRole("link", { name: "Go to the sign-in page" })).toHaveAttribute(
      "href",
      "/login",
    );
    expect(
      within(success).queryByTestId("change-password-form__change-again"),
    ).not.toBeInTheDocument();
  });

  it("posts both passwords and swaps the form for the success signal", async () => {
    changePassword.mockResolvedValue(undefined);

    renderWithIntl(<ChangePasswordForm />);
    fillAndSubmit();
    // A password typed again is no loss.
    expect(hasUnsavedWork()).toBe(false);

    await waitFor(() =>
      expect(changePassword).toHaveBeenCalledWith({
        currentPassword: "old-password",
        newPassword: "new-password-1",
      }),
    );
    expect(await screen.findByTestId("change-password-form__success")).toBeInTheDocument();
    expect(screen.queryByTestId("change-password-form")).not.toBeInTheDocument();
    expect(hasUnsavedWork()).toBe(false);
    // The confirmation replaces the form rather than appearing beside it, so a screen reader only
    // learns the change succeeded if the new content is a live region. Asserting the role keeps that
    // announcement a property of the markup instead of a side effect of whichever element renders it.
    expect(screen.getByRole("status")).toHaveTextContent("Password updated.");
  });

  it("returns to an empty form when the user chooses to change the password again", async () => {
    changePassword.mockResolvedValue(undefined);

    renderWithIntl(<ChangePasswordForm />);
    fillAndSubmit();

    fireEvent.click(await screen.findByTestId("change-password-form__change-again"));

    expect(await screen.findByTestId("change-password-form")).toBeInTheDocument();
    expect(screen.queryByTestId("change-password-form__success")).not.toBeInTheDocument();
    // The credential the user just typed must not survive into the next attempt.
    expect(screen.getByTestId("change-password-form__current-password")).toHaveValue("");
    expect(screen.getByTestId("change-password-form__new-password")).toHaveValue("");
  });

  it("takes the focus to the confirmation, and back to the form when it is asked for again", async () => {
    changePassword.mockResolvedValue(PasswordChange.SIGNED_IN);
    renderWithIntl(<ChangePasswordForm />);
    fillAndSubmit();

    expect(await screen.findByTestId("change-password-form__success")).toHaveFocus();

    fireEvent.click(screen.getByTestId("change-password-form__change-again"));
    await waitFor(() =>
      expect(screen.getByTestId("change-password-form__current-password")).toHaveFocus(),
    );
  });

  it.each(UNKNOWN_OUTCOMES)(
    "after a %s, says that the new password may already be the valid one",
    async (_case, failure) => {
      changePassword.mockRejectedValue(new HttpError(failure));

      renderWithIntl(<ChangePasswordForm />);
      fillAndSubmit();

      const banner = await screen.findByTestId("change-password-form__mutation-error");
      expect(banner).toHaveTextContent("It is not known whether your password was changed");
      expect(banner).toHaveTextContent("if your current password is refused, the change was made");
    },
  );

  it("lets the user dismiss the persistent banner without leaving the form", async () => {
    changePassword.mockRejectedValue(
      new HttpError(problem(HttpStatus.INTERNAL_SERVER_ERROR, "server-error")),
    );

    renderWithIntl(<ChangePasswordForm />);
    fillAndSubmit();

    const banner = await screen.findByTestId("change-password-form__mutation-error");
    fireEvent.click(within(banner).getByRole("button", { name: /dismiss/i }));

    await waitFor(() =>
      expect(screen.queryByTestId("change-password-form__mutation-error")).not.toBeInTheDocument(),
    );
    expect(screen.getByTestId("change-password-form")).toBeInTheDocument();
  });

  /**
   * `detail` is optional in the contract, so the form must fall back to `title` rather than hang an
   * `undefined` on the field and show the user an empty error.
   */
  it("falls back to the problem title when the API sends no detail", async () => {
    changePassword.mockRejectedValue(
      new HttpError(problem(HttpStatus.FORBIDDEN, "invalid-current-password")),
    );

    renderWithIntl(<ChangePasswordForm />);
    fillAndSubmit();

    expect(await screen.findByText("invalid-current-password")).toBeInTheDocument();
  });

  it("rejects a too-short new password before reaching the port", async () => {
    renderWithIntl(<ChangePasswordForm />);
    fillAndSubmit("old-password", "short");

    expect(
      await screen.findByText("The password must be at least 8 characters."),
    ).toBeInTheDocument();
    expect(changePassword).not.toHaveBeenCalled();
  });

  it("requires the current password before reaching the port", async () => {
    renderWithIntl(<ChangePasswordForm />);
    fillAndSubmit("", "new-password-1");

    expect(await screen.findByText("Enter your current password.")).toBeInTheDocument();
    expect(changePassword).not.toHaveBeenCalled();
  });

  // A 403 keeps the session alive: it must land on the field the user mistyped, never in
  // the banner and never as a sign-out.
  it("hangs a 403 invalid-current-password on the current-password field", async () => {
    changePassword.mockRejectedValue(
      answeredInSpanish(
        new HttpError(
          problem(HttpStatus.FORBIDDEN, "invalid-current-password", {
            detail: "The current password is not correct.",
          }),
        ),
      ),
    );

    renderWithIntl(<ChangePasswordForm />);
    fillAndSubmit();

    expect(await screen.findByText("The current password is not correct.")).toHaveAttribute(
      "lang",
      "es",
    );
    expect(screen.queryByTestId("change-password-form__mutation-error")).not.toBeInTheDocument();
    expect(screen.queryByTestId("change-password-form__success")).not.toBeInTheDocument();
  });

  it("hangs a 422 new-password-must-differ on the new-password field", async () => {
    changePassword.mockRejectedValue(
      answeredInSpanish(
        new HttpError(
          problem(HttpStatus.UNPROCESSABLE_ENTITY, "new-password-must-differ", {
            detail: "The new password must differ from the current one.",
          }),
        ),
      ),
    );

    renderWithIntl(<ChangePasswordForm />);
    fillAndSubmit();

    expect(
      await screen.findByText("The new password must differ from the current one."),
    ).toHaveAttribute("lang", "es");
    expect(screen.queryByTestId("change-password-form__mutation-error")).not.toBeInTheDocument();
  });

  it("maps 422 violations onto the fields they name", async () => {
    changePassword.mockRejectedValue(
      new HttpError(
        problem(HttpStatus.UNPROCESSABLE_ENTITY, "validation-failed", {
          violations: violations({
            field: "newPassword",
            message: "This value is too long.",
          }),
        }),
      ),
    );

    renderWithIntl(<ChangePasswordForm />);
    fillAndSubmit();

    expect(await screen.findByText("This value is too long.")).toBeInTheDocument();
    expect(screen.getByTestId("change-password-form__new-password")).toHaveFocus();
    expect(screen.queryByTestId("change-password-form__mutation-error")).not.toBeInTheDocument();
  });

  it("falls back to the persistent banner for a violation naming an unknown field", async () => {
    changePassword.mockRejectedValue(
      new HttpError(
        problem(HttpStatus.UNPROCESSABLE_ENTITY, "validation-failed", {
          violations: violations({ field: "roles", message: "Unexpected member." }),
        }),
      ),
    );

    renderWithIntl(<ChangePasswordForm />);
    fillAndSubmit();

    expect(await screen.findByTestId("change-password-form__mutation-error")).toBeInTheDocument();
  });

  /**
   * An account-level refusal is nobody's field. It reaches the persistent banner through the generic path,
   * which renders `detail ?? title` — so the API answering `account-suspended` rather than the aggregate's
   * `invalid-identity-transition` is the whole fix, and teaching the form the two types would add branches
   * that do exactly what this already does.
   */
  it("surfaces an account-level refusal in the persistent banner, in the account's own words", async () => {
    changePassword.mockRejectedValue(
      new HttpError(
        problem(HttpStatus.FORBIDDEN, "account-suspended", {
          detail: "Your account has been suspended. Contact an administrator to restore access.",
        }),
      ),
    );

    renderWithIntl(<ChangePasswordForm />);
    fillAndSubmit();

    expect(await screen.findByTestId("change-password-form__mutation-error")).toBeInTheDocument();
    expect(
      screen.getByText(
        "Your account has been suspended. Contact an administrator to restore access.",
      ),
    ).toBeInTheDocument();
    expect(screen.getByTestId("change-password-form")).toBeInTheDocument();
    expect(screen.queryByTestId("change-password-form__success")).not.toBeInTheDocument();
  });

  it("surfaces any other failure in the persistent banner, keeping the form mounted", async () => {
    changePassword.mockRejectedValue(
      new HttpError(problem(HttpStatus.INTERNAL_SERVER_ERROR, "server-error")),
    );

    renderWithIntl(<ChangePasswordForm />);
    fillAndSubmit();

    expect(await screen.findByTestId("change-password-form__mutation-error")).toBeInTheDocument();
    expect(screen.getByTestId("change-password-form")).toBeInTheDocument();
    expect(screen.queryByTestId("change-password-form__success")).not.toBeInTheDocument();
  });

  it("hands a failure that is not an HttpError to the error boundary instead of dying silently", async () => {
    // A broken container binding, not a rejected password: the form must not dress it up as one, and it must
    // not swallow it either — the submit button appearing inert is a failure mode nobody chose.
    changePassword.mockRejectedValue(new Error("the container is broken"));

    renderWithIntl(
      <CatchingBoundary>
        <ChangePasswordForm />
      </CatchingBoundary>,
    );
    fillAndSubmit();

    expect(await screen.findByTestId("boundary")).toHaveTextContent("the container is broken");
  });
});
