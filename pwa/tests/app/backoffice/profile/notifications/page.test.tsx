import { describe, it, expect, vi } from "vitest";

vi.mock("next-intl/server", () => import("../../../../_intlServer"));
import { screen } from "@testing-library/react";

import NotificationsPage, { generateMetadata } from "@/app/backoffice/profile/notifications/page";
import { renderServerWithIntl } from "../../../../_intl";

describe("Backoffice notifications page", () => {
  it("renders the notifications surface heading", async () => {
    await renderServerWithIntl(<NotificationsPage />);

    expect(screen.getByRole("heading", { level: 1, name: "Notifications" })).toBeInTheDocument();
  });

  it("declares the notifications page title in its metadata", async () => {
    const metadata = await generateMetadata();
    expect(metadata.title).toBe("Notifications");
  });
});
