import { describe, expect, it } from "vitest";
import { screen } from "@testing-library/react";
import { renderWithIntl } from "../../_intl";
import { FormField } from "@/components/erpify/FormField";

describe("FormField", () => {
  it("links the label to the input via id and htmlFor", () => {
    renderWithIntl(
      <FormField name="email" label="Email">
        <input type="email" />
      </FormField>,
    );
    const input = screen.getByLabelText("Email");
    expect(input).toBeInTheDocument();
    expect(input.tagName).toBe("INPUT");
  });

  it("marks required fields with aria and visible indicator", () => {
    renderWithIntl(
      <FormField name="email" label="Email" required>
        <input type="email" />
      </FormField>,
    );
    const input = screen.getByLabelText(/Email/);
    expect(input).toHaveAttribute("aria-required", "true");
    expect(screen.getByText("(required)")).toBeInTheDocument();
  });

  it("renders helper text and links it via aria-describedby", () => {
    renderWithIntl(
      <FormField name="email" label="Email" helper="We'll never share it.">
        <input type="email" />
      </FormField>,
    );
    const input = screen.getByLabelText("Email");
    const describedBy = input.getAttribute("aria-describedby");
    expect(describedBy).toBeTruthy();
    const helperEl = document.getElementById(describedBy as string);
    expect(helperEl).toHaveTextContent("We'll never share it.");
  });

  it("renders the explicit error and sets aria-invalid", () => {
    renderWithIntl(
      <FormField name="email" label="Email" error="Invalid format">
        <input type="email" />
      </FormField>,
    );
    expect(screen.getByLabelText("Email")).toHaveAttribute("aria-invalid", "true");
    expect(screen.getByRole("alert")).toHaveTextContent("Invalid format");
  });
});
