import { beforeEach, describe, expect, it, vi } from "vitest";
import { fireEvent, screen } from "@testing-library/react";
import { renderWithIntl } from "../_intl";
import { AuthStatus } from "@/context/shared/access/infrastructure/ui/AuthContext";
import { Routes } from "@/context/shared/routing/domain/Routes";

const push = vi.hoisted(() => vi.fn());
vi.mock("next/navigation", () => ({ useRouter: () => ({ push, refresh: vi.fn() }) }));
vi.mock("@/context/shared/access/application/useSession", () => ({
  useSession: () => ({ status: AuthStatus.AUTHENTICATED, refresh: vi.fn() }),
}));

import LandingPage from "@/app/page";

describe("the landing page", () => {
  beforeEach(() => push.mockReset());

  it("goes to the back office as soon as its button is pressed", () => {
    renderWithIntl(<LandingPage />);

    fireEvent.click(screen.getByTestId("navbar__go-to-backoffice-button"));

    expect(push).toHaveBeenCalledWith(Routes.BACKOFFICE);
  });
});
