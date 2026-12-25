import { describe, expect, it, vi, beforeEach } from "vitest";

vi.mock("next-intl/server", () => import("../../_intlServer"));
import { screen, fireEvent, waitFor } from "@testing-library/react";
import { renderToStringWithIntl, renderWithIntl } from "../../_intl";
import {
  RedeemRecoverySecretOutcomeKind,
  type RedeemRecoverySecretOutcome,
} from "@/context/backoffice/user/domain/RedeemRecoverySecretOutcome";
import { SIGNED_IN_SESSION } from "./_session";

const push = vi.fn();
vi.mock("next/navigation", () => ({
  useRouter: () => ({
    push: (...args: unknown[]) => push(...args),
    replace: vi.fn(),
    refresh: vi.fn(),
  }),
}));

const login = vi.fn();
vi.mock("@/context/shared/access/application/useSession", () => ({
  useSession: () => ({ login: (...args: unknown[]) => login(...args), status: "unauthenticated" }),
}));

let online = true;
vi.mock("@/context/shared/connectivity/infrastructure/useOnlineStatus", () => ({
  useOnlineStatus: () => online,
}));

// The success toast is the form's only positive announcement, so it is the thing a false
// success would be observed through — it is mocked to be asserted, not merely to be silenced.
const toastSuccess = vi.fn();
vi.mock("@/context/shared/notification/infrastructure/Toast", () => ({
  toastNotifier: {
    success: (...args: unknown[]) => toastSuccess(...args),
    error: vi.fn(),
    info: vi.fn(),
    warning: vi.fn(),
  },
}));

// The redeem port outcome is driven per-test via `outcome`; the form resolves the repository
// from the (mocked) DI container.
let outcome: RedeemRecoverySecretOutcome = { kind: RedeemRecoverySecretOutcomeKind.REDEEMED };
const repoRedeem = vi.fn(async (_secret: string): Promise<RedeemRecoverySecretOutcome> => outcome);
vi.mock("@/context/shared/dependency-injection/infrastructure/Container", () => ({
  container: { get: () => ({ redeem: (secret: string) => repoRedeem(secret) }) },
}));

import { Locale } from "@/context/shared/i18n/domain/Locale";
import { RecoveryRedeemForm } from "@/app/(auth)/_components/RecoveryRedeemForm";
import RecoveryPage, { generateMetadata } from "@/app/(auth)/recovery/page";
import {
  clearRecoveryRedeemed,
  peekRecoveryRedeemed,
} from "@/context/backoffice/user/application/recoveryRedeemedNotice";
import {
  clearSessionRedeemed,
  isSessionRedeemed,
} from "@/context/shared/access/infrastructure/redeemedSession";

const SECRET = "0190b1c2d3e47f5a8b6c1d2e3f4a5b60.super-secret-verifier";
const INVALID_SECRET_MESSAGE =
  "That recovery secret did not work. Check you copied all of it, then try again.";

function typeSecret(value = SECRET): void {
  fireEvent.change(screen.getByTestId("recovery-redeem-form__secret"), { target: { value } });
}

function submit(value = SECRET): void {
  typeSecret(value);
  fireEvent.click(screen.getByTestId("recovery-redeem-form__submit"));
}

beforeEach(() => {
  push.mockClear();
  login.mockReset();
  login.mockResolvedValue(SIGNED_IN_SESSION);
  toastSuccess.mockClear();
  repoRedeem.mockClear();
  outcome = { kind: RedeemRecoverySecretOutcomeKind.REDEEMED };
  online = true;
  clearRecoveryRedeemed();
  clearSessionRedeemed();
});

const SIGNED_IN_TOAST =
  "Signed in with your recovery secret. We've signed out your other sessions.";

/**
 * The window between the server render and the hydration commit is the whole subject here. In
 * it React has not wired `onSubmit`, so a submit — a click, or Enter in the field — is a NATIVE
 * form submit: no `method` means GET, no `action` means the current URL, and the one registered
 * field is appended as a query parameter. The recovery secret would land in the address bar, the
 * history entry, the `Referer` of the next request and the container access log, which has no
 * TTL and no erasure path — the exact sink this whole flow exists to keep it out of, for a
 * credential that stays valid for ten years.
 */
describe("RecoveryRedeemForm — server render, before hydration", () => {
  const html = (): string => renderToStringWithIntl(<RecoveryRedeemForm />);

  it("ships the submit disabled, so no unhydrated submit can fire the native GET", () => {
    const markup = html();

    const button = markup.match(/<button[^>]*data-testid="recovery-redeem-form__submit"[^>]*>/);
    expect(button).not.toBeNull();
    // The attribute, not the substring: the button's Tailwind classes carry `disabled:opacity-50`,
    // so a `toContain("disabled")` here passes whether or not the control is actually disabled.
    expect(button?.[0]).toMatch(/\sdisabled=""/);
  });

  it("declares itself unhydrated, which is the flag the disabled state is derived from", () => {
    // Both halves are the assertion: the negative one alone is satisfied by DELETING the
    // attribute, so the pair pins that it is absent before hydration and present after.
    expect(html()).not.toContain('data-hydrated="true"');

    renderWithIntl(<RecoveryRedeemForm />);

    expect(screen.getByTestId("recovery-redeem-form")).toHaveAttribute("data-hydrated", "true");
  });

  it("never nominates a GET target of its own", () => {
    const form = html().match(/<form[^>]*data-testid="recovery-redeem-form"[^>]*>/);

    expect(form).not.toBeNull();
    expect(form?.[0]).not.toContain("action=");
    expect(form?.[0]).not.toContain('method="get"');
  });

  it("carries the secret as a named field — which is why the disabled submit matters", () => {
    // `name="secret"` is what a native GET would turn into `?secret=<selector>.<verifier>`.
    // Asserting it is present keeps the guard above honest: if the field ever stopped being
    // named, that test would go green for the wrong reason.
    expect(html()).toContain('name="secret"');
  });
});

describe("RecoveryRedeemForm — presenting the secret", () => {
  it("hands the typed secret to the port and signs in on a redeem", async () => {
    renderWithIntl(<RecoveryRedeemForm />);
    submit();

    await waitFor(() => expect(push).toHaveBeenCalledWith("/backoffice"));
    expect(repoRedeem).toHaveBeenCalledWith(SECRET);
    expect(login).toHaveBeenCalledTimes(1);
    expect(toastSuccess).toHaveBeenCalledWith(SIGNED_IN_TOAST);
  });

  it("says so in Spanish on a Spanish page", async () => {
    renderWithIntl(<RecoveryRedeemForm />, Locale.ES);
    submit();

    await waitFor(() =>
      expect(toastSuccess).toHaveBeenCalledWith(
        "Has iniciado sesión con tu secreto de recuperación. Hemos cerrado tus otras sesiones.",
      ),
    );
  });

  it("marks the one-shot dashboard notice only once the session is confirmed, before leaving", async () => {
    // Observed at the moment of navigating: the dashboard reads the mark on its first mount.
    let markedWhenLeaving: boolean | undefined;
    push.mockImplementationOnce(() => {
      markedWhenLeaving = peekRecoveryRedeemed();
    });
    renderWithIntl(<RecoveryRedeemForm />);
    submit();

    await waitFor(() => expect(push).toHaveBeenCalledWith("/backoffice"));
    expect(markedWhenLeaving).toBe(true);
  });

  it("marks the session as redeemed after its own sign-in, which would otherwise have cleared the mark", async () => {
    // `login()` starts a session, and starting one clears the mark: set before it, this would be lost.
    let markedDuringLogin: boolean | undefined;
    login.mockImplementationOnce(async () => {
      markedDuringLogin = isSessionRedeemed();
      return SIGNED_IN_SESSION;
    });
    renderWithIntl(<RecoveryRedeemForm />);
    submit();

    await waitFor(() => expect(push).toHaveBeenCalledWith("/backoffice"));
    expect(markedDuringLogin).toBe(false);
    expect(isSessionRedeemed()).toBe(true);
  });

  it("never puts the secret anywhere but the field it was typed into", async () => {
    renderWithIntl(<RecoveryRedeemForm />);
    submit();

    await waitFor(() => expect(push).toHaveBeenCalled());
    // The destination is static; a secret riding a `?next=`-style parameter is the failure this
    // whole surface is built around.
    expect(push).toHaveBeenCalledWith("/backoffice");
    expect(window.location.search).toBe("");
  });

  /**
   * `ConnectivityButton` disables only the button, so Enter in the field reaches the form while
   * a submit is in flight. A second presentation spends another unit of the per-selector
   * redemption budget that is what makes guessing expensive, and the loser of the race taps its
   * invalid message over the winner's success.
   */
  it("swallows a second submit while one is in flight, so the secret is presented once", async () => {
    let settle: (result: RedeemRecoverySecretOutcome) => void = () => {};
    repoRedeem.mockImplementationOnce(
      () =>
        new Promise<RedeemRecoverySecretOutcome>((resolve) => {
          settle = resolve;
        }),
    );
    renderWithIntl(<RecoveryRedeemForm />);

    submit();
    await waitFor(() => expect(repoRedeem).toHaveBeenCalledTimes(1));

    fireEvent.submit(screen.getByTestId("recovery-redeem-form"));
    await new Promise((resolve) => setTimeout(resolve, 0));
    expect(repoRedeem).toHaveBeenCalledTimes(1);

    settle({ kind: RedeemRecoverySecretOutcomeKind.REDEEMED });
    await waitFor(() => expect(push).toHaveBeenCalledWith("/backoffice"));
    expect(repoRedeem).toHaveBeenCalledTimes(1);
  });

  it("frees the latch once a refused attempt settles, so the typo is retryable", async () => {
    outcome = { kind: RedeemRecoverySecretOutcomeKind.INVALID_SECRET };
    renderWithIntl(<RecoveryRedeemForm />);

    submit("wrong-secret");
    expect(await screen.findByTestId("recovery-redeem-form__invalid")).toBeInTheDocument();

    submit();
    await waitFor(() => expect(repoRedeem).toHaveBeenCalledTimes(2));
  });
});

describe("RecoveryRedeemForm — refusals", () => {
  it("restates one opaque message on a refused secret and claims nothing", async () => {
    outcome = { kind: RedeemRecoverySecretOutcomeKind.INVALID_SECRET };
    renderWithIntl(<RecoveryRedeemForm />);
    submit();

    const refusal = await screen.findByTestId("recovery-redeem-form__invalid");
    // Malformed, unknown, expired, already spent and budget-exhausted are one message on
    // purpose: anything finer tells whoever is guessing which half of a secret was right.
    expect(refusal).toHaveTextContent(INVALID_SECRET_MESSAGE);
    expect(refusal).toHaveAttribute("role", "alert");
    expect(push).not.toHaveBeenCalled();
    expect(login).not.toHaveBeenCalled();
    expect(toastSuccess).not.toHaveBeenCalled();
    expect(peekRecoveryRedeemed()).toBe(false);
    expect(isSessionRedeemed()).toBe(false);
    // The form stays: a typo and a spent secret are indistinguishable here, and the typo is the
    // recoverable one.
    expect(screen.getByTestId("recovery-redeem-form")).toBeInTheDocument();
  });

  it.each([
    [RedeemRecoverySecretOutcomeKind.SUSPENDED, "access-wall--suspended"],
    [RedeemRecoverySecretOutcomeKind.DEACTIVATED, "access-wall--deactivated"],
  ])("replaces the form with the %s wall, which invites no retry", async (kind, wall) => {
    outcome = { kind } as RedeemRecoverySecretOutcome;
    renderWithIntl(<RecoveryRedeemForm />);
    submit();

    expect(await screen.findByTestId(wall)).toBeInTheDocument();
    expect(screen.queryByTestId("recovery-redeem-form")).not.toBeInTheDocument();
    expect(push).not.toHaveBeenCalled();
    expect(toastSuccess).not.toHaveBeenCalled();
    expect(peekRecoveryRedeemed()).toBe(false);
  });

  it("surfaces the neutral retryable error when the request throws, never blaming the secret", async () => {
    repoRedeem.mockRejectedValueOnce(new Error("network down"));
    renderWithIntl(<RecoveryRedeemForm />);
    submit();

    expect(await screen.findByTestId("recovery-redeem-form__error")).toBeInTheDocument();
    expect(screen.queryByTestId("recovery-redeem-form__invalid")).not.toBeInTheDocument();
    expect(push).not.toHaveBeenCalled();
    expect(toastSuccess).not.toHaveBeenCalled();
  });

  it("does not announce a sign-in the session probe could not confirm", async () => {
    // The secret is already spent by this point, so the one thing that must not happen is a
    // success the user believes: navigating would hand RequireAuth an unauthenticated provider
    // and bounce them back out with nothing left to present.
    login.mockResolvedValue(null);
    renderWithIntl(<RecoveryRedeemForm />);
    submit();

    expect(await screen.findByTestId("recovery-redeem-form__unconfirmed")).toBeInTheDocument();
    expect(push).not.toHaveBeenCalled();
    expect(toastSuccess).not.toHaveBeenCalled();
    // The dashboard's next-step notice speaks only after a confirmed sign-in; the unconfirmed
    // copy says nothing about the password.
    expect(peekRecoveryRedeemed()).toBe(false);
  });

  it("tells the unconfirmed user not to re-present a secret that is already spent", async () => {
    // The redemption COMMITTED here — cookie set, row retired — so the neutral retryable error is
    // the wrong report: it sends the account's only credential holder back to a field that can
    // now answer nothing but the opaque refusal. It has to be distinguishable from the request
    // that never landed, which is the case above it.
    login.mockResolvedValue(null);
    renderWithIntl(<RecoveryRedeemForm />);
    submit();

    const notice = await screen.findByTestId("recovery-redeem-form__unconfirmed");

    expect(notice).toHaveTextContent("it only works once");
    expect(screen.queryByTestId("recovery-redeem-form__error")).not.toBeInTheDocument();
    expect(screen.queryByTestId("recovery-redeem-form__invalid")).not.toBeInTheDocument();
  });

  it("offers the way in the spent secret can no longer provide", async () => {
    // Without a route out of this state the user is stranded holding a valid session cookie one
    // navigation away from being inside — which is the whole defect, not the wording.
    login.mockResolvedValue(null);
    renderWithIntl(<RecoveryRedeemForm />);
    submit();

    fireEvent.click(await screen.findByTestId("recovery-redeem-form__continue"));

    expect(push).toHaveBeenCalledWith("/backoffice");
  });
});

describe("RecoveryRedeemForm — connectivity", () => {
  it("blocks the submit and says why while the browser reports no connection", () => {
    online = false;
    renderWithIntl(<RecoveryRedeemForm />);

    expect(screen.getByTestId("recovery-redeem-form__offline")).toBeInTheDocument();
    expect(screen.getByTestId("recovery-redeem-form__submit")).toBeDisabled();
  });

  it("keeps the typed secret across the offline band, so signal returning is enough", () => {
    const { rerender } = renderWithIntl(<RecoveryRedeemForm />);
    typeSecret();

    online = false;
    rerender(<RecoveryRedeemForm />);

    expect(screen.getByTestId("recovery-redeem-form__secret")).toHaveValue(SECRET);
  });
});

describe("The /recovery route", () => {
  it("names itself, so the navigation is announced", async () => {
    const metadata = await generateMetadata();
    expect(metadata.title).toBe("Use your recovery secret");
  });

  it("mounts the redeem form and nothing that reads the secret from the URL", () => {
    window.history.replaceState(null, "", `/recovery?secret=${SECRET}`);

    renderWithIntl(<RecoveryPage />);

    expect(screen.getByTestId("recovery-redeem-form")).toBeInTheDocument();
    // The field starts empty whatever the URL says: this page takes no parameters, and a secret
    // reaching it through one would already be in the history entry and the access log.
    expect(screen.getByTestId("recovery-redeem-form__secret")).toHaveValue("");

    window.history.replaceState(null, "", "/recovery");
  });
});
