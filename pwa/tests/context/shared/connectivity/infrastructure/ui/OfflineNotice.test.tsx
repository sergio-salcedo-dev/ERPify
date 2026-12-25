import { describe, it, expect } from "vitest";
import { screen } from "@testing-library/react";
import { renderWithIntl } from "../../../../../_intl";
import { OfflineNotice } from "@/context/shared/connectivity/infrastructure/ui/OfflineNotice";

describe("OfflineNotice", () => {
  it("announces the offline copy through a polite live region", () => {
    renderWithIntl(<OfflineNotice testId="offline" />);

    const notice = screen.getByRole("status");
    expect(notice).toHaveAttribute("aria-live", "polite");
    expect(notice).toHaveTextContent("No connection. Try again when you're back online.");
    expect(screen.getByTestId("offline")).toBe(notice);
  });
});
