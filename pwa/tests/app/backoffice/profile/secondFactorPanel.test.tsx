import {
  claimDeparture,
  DepartureReason,
  releaseDeparture,
} from "@/context/shared/navigation/application/departure";
import { hasUnsavedWork } from "@/context/shared/navigation/application/unsavedWork";
import { answeredInSpanish } from "../../../_answeredInSpanish";
import { describe, it, expect, beforeEach, vi } from "vitest";
import { act, fireEvent, screen, waitFor } from "@testing-library/react";
import { endHeldMove, noteSessionGone } from "@/context/shared/navigation/application/heldMove";
import { copies } from "../../../_copies";
import { renderWithIntl } from "../../../_intl";
import { UNKNOWN_OUTCOMES } from "../../../_unknownOutcomes";

const me = vi.hoisted(() => vi.fn());
const factors = vi.hoisted(() => ({
  enrol: vi.fn(),
  confirm: vi.fn(),
  regenerateRecoveryCodes: vi.fn(),
  disable: vi.fn(),
}));

vi.mock("@/context/shared/dependency-injection/infrastructure/Container", () => ({
  container: {
    get: (token: string) => {
      if (token === "SecondFactorRepository") return factors;
      return { me: (...args: unknown[]) => me(...args) };
    },
  },
}));

vi.mock("@/context/shared/notification/infrastructure/Toast", () => ({
  toastNotifier: { success: vi.fn(), error: vi.fn(), info: vi.fn(), warning: vi.fn() },
}));

import { SecondFactorPanel } from "@/app/backoffice/profile/_components/SecondFactorPanel";
import { AuthProvider } from "@/context/shared/access/infrastructure/ui/AuthProvider";
import { UserStatus } from "@/context/shared/access/domain/UserStatus";
import { Role } from "@/context/shared/access/domain/Role";
import { HttpError } from "@/context/shared/http-client/domain/HttpError";
import type { Identity } from "@/context/shared/access/domain/Identity";
import { SecondFactorActivationUnreadable } from "@/context/shared/access/domain/SecondFactor";
import { recoveryCodesWaitToBeRead } from "@/context/shared/access/application/unreadRecoveryCodes";
import {
  deferCredentialReplacementReload,
  resetCredentialReplacementForTests,
} from "@/context/shared/navigation/infrastructure/credentialReplacement";

const PASSWORD = "correct-horse-battery";
const SECRET = "JBSWY3DPEHPK3PXP";
const URI = `otpauth://totp/ERPify:me%40erpify.test?secret=${SECRET}&issuer=ERPify`;
const CODES = Array.from({ length: 10 }, (_, i) => `7KQ2-M9XH-${String(i).padStart(4, "0")}`);

const ME: Identity = {
  id: "0190ffff-aaaa-7bbb-8ccc-0d1e2f3a4b5c",
  email: "me@erpify.test",
  status: UserStatus.ACTIVE,
  roles: [Role.VIEWER],
  permissions: [],
  secondFactorEnabled: false,
};

function refusal(type: string, status: number): HttpError {
  return new HttpError({
    type,
    title: type,
    status,
    instance: "0190ffff-aaaa-7bbb-8ccc-0d1e2f3a4b60",
    "correlation-id": "0190ffff-aaaa-7bbb-8ccc-0d1e2f3a4b61",
  });
}

function renderPanel(): void {
  renderWithIntl(
    <AuthProvider>
      <SecondFactorPanel />
    </AuthProvider>,
  );
}

async function prove(act: string, code?: string): Promise<void> {
  fireEvent.change(await screen.findByTestId(`second-factor__${act}-password`), {
    target: { value: PASSWORD },
  });
  if (code !== undefined) {
    fireEvent.change(screen.getByTestId(`second-factor__${act}-code`), { target: { value: code } });
  }
  fireEvent.click(screen.getByTestId(`second-factor__${act}-confirm`));
}

async function enrolAndConfirm(): Promise<void> {
  fireEvent.click(await screen.findByTestId("second-factor__enable"));
  await prove("enrol");
  fireEvent.change(await screen.findByTestId("second-factor__confirm-code"), {
    target: { value: "123456" },
  });
  // The closing dialog gives the focus back first.
  await waitFor(() => expect(screen.getByTestId("second-factor__title")).toHaveFocus());
  press("second-factor__confirm-submit");
}

/** A click as a browser does it: what is pressed takes the focus first. */
function press(testId: string): void {
  act(() => screen.getByTestId(testId).focus());
  fireEvent.click(screen.getByTestId(testId));
}

describe("<SecondFactorPanel>", () => {
  beforeEach(() => {
    vi.clearAllMocks();
    resetCredentialReplacementForTests();
    endHeldMove();
    me.mockResolvedValue(ME);
    factors.enrol.mockResolvedValue({ secret: SECRET, provisioningUri: URI });
    factors.confirm.mockResolvedValue({
      enabledAt: "2026-12-01T10:00:00+00:00",
      recoveryCodes: CODES,
      accessSuspended: false,
    });
  });

  it("says it is off and offers the setup", async () => {
    renderPanel();

    expect(await screen.findByTestId("second-factor__state")).toHaveTextContent("Off");
    expect(screen.getByTestId("second-factor__enable")).toBeInTheDocument();
    expect(screen.queryByTestId("second-factor__disable")).not.toBeInTheDocument();
  });

  it("enrols behind the password, shows the secret, and turns on with a code", async () => {
    renderPanel();

    fireEvent.click(await screen.findByTestId("second-factor__enable"));
    await prove("enrol");

    expect(await screen.findByTestId("second-factor__secret")).toHaveTextContent(SECRET);
    expect(screen.getByTestId("second-factor__uri")).toHaveTextContent(URI);
    expect(screen.getByTestId("second-factor__secret-copy")).toBeInTheDocument();
    expect(factors.enrol).toHaveBeenCalledWith({ currentPassword: PASSWORD });
    expect(hasUnsavedWork()).toBe(true);

    fireEvent.change(screen.getByTestId("second-factor__confirm-code"), {
      target: { value: "123456" },
    });
    fireEvent.click(screen.getByTestId("second-factor__confirm-submit"));

    const list = await screen.findByTestId("second-factor__codes-list");
    expect(factors.confirm).toHaveBeenCalledWith("123456");
    for (const code of CODES) expect(list).toHaveTextContent(code);
    // The secret is gone the moment the factor is on, and the session now says it is.
    expect(screen.queryByTestId("second-factor__secret")).not.toBeInTheDocument();
    expect(screen.getByTestId("second-factor__state")).toHaveTextContent("On");
  });

  it("keeps the focus on the panel when the setup is left, finished or cannot be read", async () => {
    renderPanel();
    const title = screen.getByTestId("second-factor__title");

    fireEvent.click(await screen.findByTestId("second-factor__enable"));
    await prove("enrol");
    await screen.findByTestId("second-factor__cancel-enrolment");
    await waitFor(() => expect(title).toHaveFocus());
    press("second-factor__cancel-enrolment");
    expect(title).toHaveFocus();

    factors.confirm.mockRejectedValueOnce(new SecondFactorActivationUnreadable());
    await enrolAndConfirm();
    await screen.findByTestId("second-factor__activation-unreadable");
    expect(title).toHaveFocus();
  });

  it("keeps the focus on the panel when the codes take the place of the setup", async () => {
    renderPanel();

    await enrolAndConfirm();
    await screen.findByTestId("second-factor__codes");

    expect(screen.getByTestId("second-factor__title")).toHaveFocus();
  });

  it("shows the recovery codes once: acknowledging removes them for good", async () => {
    renderPanel();
    await enrolAndConfirm();
    await screen.findByTestId("second-factor__codes");

    fireEvent.click(screen.getByTestId("second-factor__codes-acknowledge"));

    expect(screen.queryByTestId("second-factor__codes")).not.toBeInTheDocument();
    expect(document.body).not.toHaveTextContent(CODES[0]);
    expect(screen.getByTestId("second-factor__disable")).toBeInTheDocument();
  });

  it("puts the setup's secret out of sight once the session is gone, until it is asked for", async () => {
    renderPanel();
    fireEvent.click(await screen.findByTestId("second-factor__enable"));
    await prove("enrol");
    await screen.findByTestId("second-factor__secret");

    act(() => noteSessionGone());
    const show = await screen.findByTestId("second-factor__show-secret");
    expect(document.body).not.toHaveTextContent(SECRET);
    expect(screen.queryByTestId("second-factor__uri-copy")).toBeNull();

    fireEvent.click(show);
    expect(screen.getByTestId("second-factor__uri")).toHaveTextContent(URI);
    await copies("second-factor__secret-copy", SECRET);
  });

  it("puts the codes out of sight once the session is gone, until they are asked for", async () => {
    renderPanel();
    await enrolAndConfirm();
    await screen.findByTestId("second-factor__codes-list");

    act(() => noteSessionGone());
    const show = await screen.findByTestId("second-factor__show-codes");
    for (const code of CODES) expect(document.body).not.toHaveTextContent(code);
    expect(screen.queryByTestId("second-factor__codes-copy")).toBeNull();

    fireEvent.click(show);
    expect(screen.getByTestId("second-factor__codes-list")).toHaveTextContent(CODES[9]);
    await copies("second-factor__codes-copy", CODES.join("\n"));
  });

  it("shows the codes and the way to sign in to somebody suspended meanwhile", async () => {
    factors.confirm.mockResolvedValueOnce({
      enabledAt: "2026-12-01T10:00:00+00:00",
      recoveryCodes: CODES,
      accessSuspended: true,
    });
    renderPanel();
    await enrolAndConfirm();

    fireEvent.click(await screen.findByTestId("second-factor__show-codes"));
    expect(screen.getByTestId("second-factor__codes-list")).toHaveTextContent(CODES[0]);
    expect(screen.getByTestId("second-factor__sign-in")).toHaveAttribute("href", "/login");

    fireEvent.click(screen.getByTestId("second-factor__codes-acknowledge"));

    expect(screen.getByTestId("second-factor__signed-out")).toBeInTheDocument();
    expect(screen.queryByTestId("second-factor__disable")).not.toBeInTheDocument();
  });

  it("keeps a refused confirmation code on its field", async () => {
    factors.confirm.mockRejectedValueOnce(
      answeredInSpanish(refusal("invalid-second-factor-code", 403)),
    );
    renderPanel();

    await enrolAndConfirm();

    expect(await screen.findByText("invalid-second-factor-code")).toHaveAttribute("lang", "es");
    expect(screen.getByTestId("second-factor__secret")).toBeInTheDocument();
  });

  it("goes back to the start when the setup has closed", async () => {
    factors.confirm.mockRejectedValueOnce(refusal("second-factor-not-enrolled", 409));
    renderPanel();

    await enrolAndConfirm();

    expect(await screen.findByTestId("second-factor__enrolment-closed")).toBeInTheDocument();
    expect(screen.getByTestId("second-factor__error")).toBeInTheDocument();
    expect(screen.queryByTestId("second-factor__secret")).not.toBeInTheDocument();
    expect(screen.getByTestId("second-factor__enable")).toBeInTheDocument();
  });

  it("turns off with the password and a code, and says it is off", async () => {
    me.mockResolvedValue({ ...ME, secondFactorEnabled: true });
    factors.disable.mockResolvedValue(undefined);
    renderPanel();

    fireEvent.click(await screen.findByTestId("second-factor__disable"));
    await prove("disable", "7KQ2-M9XH-0001");

    await waitFor(() =>
      expect(factors.disable).toHaveBeenCalledWith({
        currentPassword: PASSWORD,
        code: "7KQ2-M9XH-0001",
      }),
    );
    expect(await screen.findByTestId("second-factor__enable")).toBeInTheDocument();
    expect(screen.getByTestId("second-factor__state")).toHaveTextContent("Off");
  });

  it("issues new recovery codes behind the password and a code", async () => {
    me.mockResolvedValue({ ...ME, secondFactorEnabled: true });
    factors.regenerateRecoveryCodes.mockResolvedValue(CODES);
    renderPanel();

    fireEvent.click(await screen.findByTestId("second-factor__regenerate"));
    await prove("regenerate", "123456");

    expect(await screen.findByTestId("second-factor__codes-list")).toHaveTextContent(CODES[9]);
    expect(factors.regenerateRecoveryCodes).toHaveBeenCalledWith({
      currentPassword: PASSWORD,
      code: "123456",
    });
  });

  it("follows a stale session the way the server does: a code demanded, then already enabled", async () => {
    // The session said "off" while another tab had turned the factor on: the enrolment's re-proof asks for that
    // factor's code (403), the dialog then asks for it, and behind a valid one the API refuses to re-issue (409).
    factors.enrol
      .mockRejectedValueOnce(refusal("invalid-second-factor-code", 403))
      .mockRejectedValueOnce(refusal("second-factor-already-enabled", 409));
    renderPanel();

    fireEvent.click(await screen.findByTestId("second-factor__enable"));
    await prove("enrol");
    const code = await screen.findByTestId("second-factor__enrol-code");
    expect(screen.getByTestId("second-factor__state")).toHaveTextContent("On");

    fireEvent.change(code, { target: { value: "123456" } });
    fireEvent.click(screen.getByTestId("second-factor__enrol-confirm"));

    expect(await screen.findByTestId("second-factor__error")).toHaveTextContent(
      "second-factor-already-enabled",
    );
    expect(factors.enrol).toHaveBeenLastCalledWith({ currentPassword: PASSWORD, code: "123456" });
    expect(screen.queryByTestId("second-factor__enrolment-closed")).not.toBeInTheDocument();
  });

  it.each(UNKNOWN_OUTCOMES)(
    "after a %s, does not say that turning it off failed",
    async (_case, failure) => {
      me.mockResolvedValue({ ...ME, secondFactorEnabled: true });
      factors.disable.mockRejectedValueOnce(new HttpError(failure));
      renderPanel();

      fireEvent.click(await screen.findByTestId("second-factor__disable"));
      await prove("disable", "123456");

      const surface = await screen.findByTestId("second-factor__error");
      expect(surface).toHaveTextContent(
        "It is not known whether two-step verification was changed",
      );
      expect(surface).toHaveTextContent("Reload the page to see whether it is on");
    },
  );

  it("does not call a missing factor a closed setup when turning it off", async () => {
    me.mockResolvedValue({ ...ME, secondFactorEnabled: true });
    factors.disable.mockRejectedValueOnce(refusal("second-factor-not-enrolled", 409));
    renderPanel();

    fireEvent.click(await screen.findByTestId("second-factor__disable"));
    await prove("disable", "123456");

    expect(await screen.findByTestId("second-factor__error")).toBeInTheDocument();
    expect(screen.queryByTestId("second-factor__enrolment-closed")).not.toBeInTheDocument();
    expect(screen.getByTestId("second-factor__state")).toHaveTextContent("Off");
  });

  it("says the factor is very likely on when the activation's answer cannot be read", async () => {
    factors.confirm.mockRejectedValueOnce(new SecondFactorActivationUnreadable());
    renderPanel();

    await enrolAndConfirm();

    expect(await screen.findByTestId("second-factor__activation-unreadable")).toBeInTheDocument();
    expect(screen.getByTestId("second-factor__state")).toHaveTextContent("On");
    expect(screen.getByTestId("second-factor__regenerate")).toBeInTheDocument();
  });

  it("shows the codes although another request was refused before they came", async () => {
    let answer!: (enabled: unknown) => void;
    factors.confirm.mockReturnValueOnce(new Promise((resolve) => (answer = resolve)));
    renderPanel();
    await enrolAndConfirm();
    await waitFor(() => expect(factors.confirm).toHaveBeenCalled());

    const leave = vi.fn();
    expect(deferCredentialReplacementReload(leave)).toBe(true);
    answer({
      enabledAt: "2026-12-01T10:00:00+00:00",
      recoveryCodes: CODES,
      accessSuspended: false,
    });

    await screen.findByTestId("second-factor__codes");
    // The codes register in an effect, which may run after they are on screen.
    await waitFor(() => expect(recoveryCodesWaitToBeRead()).toBe(true));
    expect(leave).not.toHaveBeenCalled();

    fireEvent.click(screen.getByTestId("second-factor__codes-acknowledge"));
    expect(leave).toHaveBeenCalledTimes(1);
    expect(recoveryCodesWaitToBeRead()).toBe(false);
  });

  it("lets the page go once the code is refused", async () => {
    let refuse!: (error: unknown) => void;
    factors.confirm.mockReturnValueOnce(new Promise((_, reject) => (refuse = reject)));
    renderPanel();
    await enrolAndConfirm();
    await waitFor(() => expect(factors.confirm).toHaveBeenCalled());
    const leave = vi.fn();
    deferCredentialReplacementReload(leave);

    refuse(refusal("invalid-second-factor-code", 422));

    await waitFor(() => expect(leave).toHaveBeenCalledTimes(1));
  });

  it("holds the credential-replaced reload and guards leaving while the codes are shown", async () => {
    const add = vi.spyOn(globalThis, "addEventListener");
    const remove = vi.spyOn(globalThis, "removeEventListener");
    renderPanel();
    await enrolAndConfirm();
    await screen.findByTestId("second-factor__codes");

    // The codes are on screen a moment before the effect that guards them has run.
    await waitFor(() => expect(add).toHaveBeenCalledWith("beforeunload", expect.any(Function)));
    const reload = vi.fn();
    expect(deferCredentialReplacementReload(reload)).toBe(true);

    fireEvent.click(screen.getByTestId("second-factor__codes-acknowledge"));

    expect(reload).toHaveBeenCalledTimes(1);
    expect(remove).toHaveBeenCalledWith("beforeunload", expect.any(Function));
    expect(screen.getByTestId("second-factor__title")).toHaveFocus();
    add.mockRestore();
    remove.mockRestore();
  });

  it("warns before the codes are lost, except to somebody who was told already", async () => {
    renderPanel();
    await enrolAndConfirm();
    await screen.findByTestId("second-factor__codes");
    const isWarned = () =>
      !globalThis.dispatchEvent(new Event("beforeunload", { cancelable: true }));

    expect(hasUnsavedWork()).toBe(true);
    await waitFor(() => expect(isWarned()).toBe(true));
    for (const told of [DepartureReason.ORGANIZATION_SWITCH, DepartureReason.SESSION_MOVED]) {
      claimDeparture(told);
      expect(isWarned()).toBe(false);
      releaseDeparture();
    }
  });
});
