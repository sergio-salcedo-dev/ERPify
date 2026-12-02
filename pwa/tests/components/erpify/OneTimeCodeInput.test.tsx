import { describe, expect, it } from "vitest";
import { render, screen } from "@testing-library/react";
import type { ComponentProps } from "react";
import { OneTimeCodeInput } from "@/components/erpify";

describe("<OneTimeCodeInput>", () => {
  it("is a text field the OS can fill with a one-time code and no assistant reads or rewrites", () => {
    render(<OneTimeCodeInput data-testid="code" />);
    const field = screen.getByTestId("code");

    expect(field).toHaveAttribute("type", "text");
    expect(field).toHaveAttribute("autocomplete", "one-time-code");
    expect(field).toHaveAttribute("inputmode", "text");
    expect(field).toHaveAttribute("spellcheck", "false");
    expect(field).toHaveAttribute("autocorrect", "off");
    expect(field).toHaveAttribute("autocapitalize", "none");
  });

  it("refuses to become another type, whatever a caller spreads", () => {
    const smuggled = { type: "number" } as unknown as ComponentProps<typeof OneTimeCodeInput>;
    render(<OneTimeCodeInput {...smuggled} data-testid="code" />);

    expect(screen.getByTestId("code")).toHaveAttribute("type", "text");
  });
});
