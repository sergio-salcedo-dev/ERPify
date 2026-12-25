import { afterEach, describe, expect, it, vi } from "vitest";
import { fireEvent, screen, waitFor } from "@testing-library/react";
import { renderWithIntl } from "../../_intl";
import { CorrelationIdChip } from "@/components/erpify/CorrelationIdChip";

describe("CorrelationIdChip", () => {
  afterEach(() => {
    vi.useRealTimers();
  });

  it("exposes the full ID via the accessible name and the visible chip", () => {
    renderWithIntl(<CorrelationIdChip id="01926e7e-7b8a-7c4e-9f31-a2b7d1e4f5c6" />);
    expect(screen.getByRole("button")).toHaveAccessibleName(
      /Copy correlation ID 01926e7e-7b8a-7c4e-9f31-a2b7d1e4f5c6/,
    );
    expect(screen.getByTestId("correlation-id-display")).toHaveTextContent(
      "01926e7e-7b8a-7c4e-9f31-a2b7d1e4f5c6",
    );
  });

  it("copies the full ID to the clipboard and announces 'Copied'", async () => {
    const writeText = vi.fn().mockResolvedValue(undefined);
    Object.assign(navigator, { clipboard: { writeText } });

    renderWithIntl(<CorrelationIdChip id="01926e7e-7b8a-7c4e-9f31-a2b7d1e4f5c6" />);
    fireEvent.click(screen.getByRole("button"));

    await waitFor(() => {
      expect(writeText).toHaveBeenCalledWith("01926e7e-7b8a-7c4e-9f31-a2b7d1e4f5c6");
    });
    await waitFor(() => {
      expect(document.querySelector("[data-live-announcer]")).toHaveTextContent("Copied");
    });
    expect(screen.getByRole("button").querySelector("[role='status']")).toBeNull();
  });

  it("announces a failed copy instead of swallowing it", async () => {
    const writeText = vi.fn().mockRejectedValue(new Error("denied"));
    Object.assign(navigator, { clipboard: { writeText } });

    renderWithIntl(<CorrelationIdChip id="01926e7e-7b8a-7c4e-9f31-a2b7d1e4f5c6" />);
    fireEvent.click(screen.getByRole("button"));

    await waitFor(() => {
      expect(document.querySelector("[data-live-announcer]")).toHaveTextContent("Copy failed");
    });
    expect(screen.getByRole("button")).toHaveAttribute("data-copy-status", "error");
    expect(screen.getByRole("button")).toHaveAttribute(
      "title",
      "Copy correlation ID 01926e7e-7b8a-7c4e-9f31-a2b7d1e4f5c6",
    );
    // A sighted user without a screen reader gets the failure from the icon, not the live region.
    expect(screen.getByRole("button").querySelector("svg.lucide-x")).not.toBeNull();
  });

  it("names the token the same way in its tooltip as in its accessible name", () => {
    renderWithIntl(
      <CorrelationIdChip id="01926e7e-7b8a-7c4e-9f31-a2b7d1e4f5c6" label="Error ID:" />,
    );
    const button = screen.getByRole("button");
    expect(button).toHaveAttribute(
      "title",
      "Copy correlation ID 01926e7e-7b8a-7c4e-9f31-a2b7d1e4f5c6",
    );
    expect(button).toHaveAccessibleName("Copy correlation ID 01926e7e-7b8a-7c4e-9f31-a2b7d1e4f5c6");
  });

  it("renders the optional label prefix when supplied", () => {
    renderWithIntl(<CorrelationIdChip id="abcdef0123456789" label="Error ID:" />);
    // The label reads as muted prose alongside — not inside — the copy token,
    // so the copy control's accessible name stays the id alone.
    expect(screen.getByText("Error ID:")).toBeInTheDocument();
    expect(screen.getByRole("button")).toHaveAccessibleName("Copy correlation ID abcdef0123456789");
  });

  it("does not truncate when the ID is short enough", () => {
    renderWithIntl(<CorrelationIdChip id="short-id" />);
    expect(screen.getByTestId("correlation-id-display")).toHaveTextContent("short-id");
  });
});
