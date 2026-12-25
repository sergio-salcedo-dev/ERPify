import { describe, it, expect, vi } from "vitest";

vi.mock("next-intl/server", () => import("../../../_intlServer"));
import { generateMetadata } from "@/app/backoffice/banks/new/page";

describe("New bank page metadata", () => {
  it("declares the new bank page title", async () => {
    const metadata = await generateMetadata();
    expect(metadata.title).toBe("New bank");
  });
});
