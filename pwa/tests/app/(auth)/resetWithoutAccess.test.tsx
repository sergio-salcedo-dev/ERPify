import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { fireEvent, screen } from "@testing-library/react";
import { ResetPasswordForm } from "@/app/(auth)/_components/ResetPasswordForm";
import { AuthProvider } from "@/context/shared/access/infrastructure/ui";
import { container } from "@/context/shared/dependency-injection/infrastructure/Container";
import type { HttpClient } from "@/context/shared/http-client/domain/HttpClient";
import { FetchHttpClient } from "@/context/shared/http-client/infrastructure/FetchHttpClient";
import { Locale } from "@/context/shared/i18n/domain/Locale";
import { renderWithIntl } from "../../_intl";

vi.mock("next/navigation", () => ({
  useSearchParams: () => new URLSearchParams(window.location.search),
  useRouter: () => ({ push: vi.fn(), replace: vi.fn(), refresh: vi.fn() }),
  usePathname: () => "/reset-password",
}));

const RESET = "/api/v1/backoffice/reset-password";
const asked: string[] = [];

/** The API as it answers a suspended person: the reset is done and named so, and nobody is signed in. */
async function api(input: RequestInfo | URL): Promise<Response> {
  const url = input instanceof Request ? input.url : String(input);
  asked.push(url);
  if (url.endsWith(RESET)) {
    return new Response(JSON.stringify({ data: { reason: "access-suspended" } }), {
      status: 200,
      headers: { "Content-Type": "application/json" },
    });
  }
  return new Response(
    JSON.stringify({ type: "unauthenticated", title: "Unauthenticated", status: 401 }),
    { status: 401, headers: { "Content-Type": "application/problem+json" } },
  );
}

beforeEach(() => {
  asked.length = 0;
  // Under test the container hands out a client that answers nothing; this sequence is about the real one.
  container.snapshot();
  container.unbind("HttpClient");
  container.bind<HttpClient>("HttpClient").to(FetchHttpClient).inSingletonScope();
  vi.stubGlobal("fetch", vi.fn(api));
  window.history.replaceState(null, "", "/reset-password?token=selector.verifier");
});

afterEach(() => {
  vi.unstubAllGlobals();
  container.restore();
});

/** The form, the adapter, the transport and the session provider are the shipped ones: only the network is not. */
describe.each([
  [
    Locale.EN,
    "Password saved, access suspended",
    "Ask your administrator to restore it",
    "Sign in",
  ],
  [
    Locale.ES,
    "Contraseña guardada, acceso suspendido",
    "Pide a tu administrador que lo restablezca",
    "Iniciar sesión",
  ],
])("a suspended person who resets their password (%s)", (locale, title, whom, signIn) => {
  it("reads that it is saved, whom to ask, and can leave for sign-in", async () => {
    renderWithIntl(
      <AuthProvider>
        <ResetPasswordForm />
      </AuthProvider>,
      locale,
    );
    fireEvent.change(screen.getByTestId("reset-password-form__password"), {
      target: { value: "a-brand-new-strong-password" },
    });
    fireEvent.click(screen.getByTestId("reset-password-form__submit"));

    expect(await screen.findByRole("heading", { name: title })).toBeInTheDocument();
    expect(screen.getByTestId("access-wall--password-set-suspended")).toHaveTextContent(whom);
    expect(screen.getByRole("link", { name: signIn })).toHaveAttribute("href", "/login");
    expect(screen.queryByTestId("reset-password-form__continue")).not.toBeInTheDocument();
    expect(asked.filter((url) => url.endsWith(RESET))).toHaveLength(1);
  });
});
