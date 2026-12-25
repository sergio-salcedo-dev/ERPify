import { beforeEach, describe, expect, it, vi } from "vitest";
import { fireEvent, screen } from "@testing-library/react";
import { renderWithIntl } from "../../_intl";

vi.mock("next/navigation", () => ({
  useSearchParams: () => new URLSearchParams("token=selector.verifier"),
  useRouter: () => ({ push: vi.fn(), replace: vi.fn(), refresh: vi.fn() }),
}));
vi.mock("@/context/shared/access/application/useSession", () => ({
  useSession: () => ({ login: vi.fn(), status: "unauthenticated" }),
}));

let online = true;
vi.mock("@/context/shared/connectivity/infrastructure/useOnlineStatus", () => ({
  useOnlineStatus: () => online,
}));

// Every submission stays in flight.
const pending = vi.fn(() => new Promise<never>(() => {}));
vi.mock("@/context/shared/dependency-injection/infrastructure/Container", () => ({
  container: {
    get: () => ({ request: pending, reset: pending, accept: pending, redeem: pending }),
  },
}));

import { ForgotPasswordForm } from "@/app/(auth)/_components/ForgotPasswordForm";
import { RecoveryRedeemForm } from "@/app/(auth)/_components/RecoveryRedeemForm";
import { ResetPasswordForm } from "@/app/(auth)/_components/ResetPasswordForm";
import { TokenActionScreen } from "@/app/(auth)/_components/TokenActionScreen";
import { Locale } from "@/context/shared/i18n/domain/Locale";

const SECRET = "0190b1c2d3e47f5a8b6c1d2e3f4a5b60.super-secret-verifier";

describe.each([
  ["forgot-password-form", "email", "ana@obra.test", ForgotPasswordForm],
  ["reset-password-form", "password", "a-strong-password", ResetPasswordForm],
  ["accept-invitation-form", "password", "a-strong-password", TokenActionScreen],
  ["recovery-redeem-form", "secret", SECRET, RecoveryRedeemForm],
])("%s in Spanish", (form, field, value, Form) => {
  beforeEach(() => {
    online = true;
    pending.mockClear();
  });

  it("says in Spanish that there is no connection", () => {
    online = false;
    renderWithIntl(<Form />, Locale.ES);

    expect(screen.getByTestId(`${form}__offline`)).toHaveTextContent(
      "Sin conexión. Inténtalo de nuevo cuando la recuperes.",
    );
  });

  it("names its button in Spanish while the submission is in flight", async () => {
    renderWithIntl(<Form />, Locale.ES);
    fireEvent.change(screen.getByTestId(`${form}__${field}`), { target: { value } });
    fireEvent.click(screen.getByTestId(`${form}__submit`));

    expect(await screen.findByRole("button", { name: "Enviando…" })).toBeDisabled();
    expect(pending).toHaveBeenCalledTimes(1);
  });
});
