import { act, fireEvent, screen } from "@testing-library/react";
import { afterEach, expect, it, vi } from "vitest";
import { renderWithIntl } from "../../_intl";
import { memberOf, sessionIn } from "../_organizations";

/** The real provider and guard: once the session is over, the guard would send the page to sign in. */
const { me, revokeCurrent, hardNavigate, replace } = vi.hoisted(() => ({
  me: vi.fn(),
  revokeCurrent: vi.fn(() => Promise.resolve()),
  hardNavigate: vi.fn(),
  replace: vi.fn(),
}));
vi.mock("@/context/shared/dependency-injection/infrastructure/Container", () => ({
  container: { get: () => ({ me, revokeCurrent }) },
}));
vi.mock("@/context/shared/navigation/infrastructure/hardNavigate", () => ({ hardNavigate }));
vi.mock("next/navigation", () => {
  const router = { replace };
  return {
    useRouter: () => router,
    usePathname: () => "/choose-organization",
    useSearchParams: () => new URLSearchParams(),
  };
});

import { ChooseOrganization } from "@/app/(auth)/_components/ChooseOrganization";
import { AuthProvider } from "@/context/shared/access/infrastructure/ui/AuthProvider";
import { releaseDeparture } from "@/context/shared/navigation/application/departure";

afterEach(() => releaseDeparture());

it("ends at the start of the site and not at the sign-in page", async () => {
  me.mockResolvedValue(sessionIn(memberOf(["Norte", "Sur"]), { chooseOrganization: true }).user);
  renderWithIntl(
    <AuthProvider>
      <ChooseOrganization />
    </AuthProvider>,
  );

  const button = await screen.findByRole("button", { name: "Sign out" });
  await act(async () => fireEvent.click(button));

  expect(revokeCurrent).toHaveBeenCalledWith(3_000);
  expect(screen.queryByTestId("choose-organization")).toBeNull();
  expect(hardNavigate.mock.calls).toEqual([["/", expect.any(Function)]]);
  expect(replace).not.toHaveBeenCalled();
});
