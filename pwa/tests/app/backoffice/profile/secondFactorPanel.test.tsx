import { describe, it, expect, beforeEach, vi } from "vitest";
import { fireEvent, render, screen, waitFor } from "@testing-library/react";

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
  render(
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
  fireEvent.click(screen.getByTestId("second-factor__confirm-submit"));
}

describe("<SecondFactorPanel>", () => {
  beforeEach(() => {
    vi.clearAllMocks();
    me.mockResolvedValue(ME);
    factors.enrol.mockResolvedValue({ secret: SECRET, provisioningUri: URI });
    factors.confirm.mockResolvedValue({
      enabledAt: "2026-12-01T10:00:00+00:00",
      recoveryCodes: CODES,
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

  it("shows the recovery codes once: acknowledging removes them for good", async () => {
    renderPanel();
    await enrolAndConfirm();
    await screen.findByTestId("second-factor__codes");

    fireEvent.click(screen.getByTestId("second-factor__codes-acknowledge"));

    expect(screen.queryByTestId("second-factor__codes")).not.toBeInTheDocument();
    expect(document.body).not.toHaveTextContent(CODES[0]);
    expect(screen.getByTestId("second-factor__disable")).toBeInTheDocument();
  });

  it("keeps a refused confirmation code on its field", async () => {
    factors.confirm.mockRejectedValueOnce(refusal("invalid-second-factor-code", 403));
    renderPanel();

    await enrolAndConfirm();

    expect(await screen.findByText("invalid-second-factor-code")).toBeInTheDocument();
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

  it("keeps any other refusal on the persistent banner and corrects a stale picture of the factor", async () => {
    factors.enrol.mockRejectedValueOnce(refusal("second-factor-already-enabled", 409));
    renderPanel();

    fireEvent.click(await screen.findByTestId("second-factor__enable"));
    await prove("enrol");

    expect(await screen.findByTestId("second-factor__error")).toHaveTextContent(
      "second-factor-already-enabled",
    );
    expect(screen.getByTestId("second-factor__state")).toHaveTextContent("On");
  });
});
