import { afterEach, beforeEach, describe, expect, it } from "vitest";
import { render } from "@testing-library/react";
import { StatusBadge } from "@/components/erpify";
import { misdeclaredWords } from "./_spokenLanguage";

/** The instrument the Spanish page tests rest on, shown to find what it claims to find. */
describe("misdeclaredWords", () => {
  beforeEach(() => {
    document.documentElement.lang = "es";
  });
  afterEach(() => {
    document.documentElement.removeAttribute("lang");
  });

  it("admits Spanish declared Spanish and English declared English", () => {
    render(
      <>
        <h1>Bancos</h1>
        <button lang="en">Dismiss</button>
      </>,
    );
    expect(misdeclaredWords()).toEqual([]);
  });

  it("names English left under a Spanish declaration, and Spanish under an English one", () => {
    render(
      <>
        <p>Not a word of the catalogue</p>
        <p lang="en">Mostrar IBAN</p>
      </>,
    );
    expect(misdeclaredWords()).toEqual(["es: Not a word of the catalogue", "en: Mostrar IBAN"]);
  });

  it("names words with no declared language", () => {
    document.documentElement.removeAttribute("lang");
    render(<p>Mostrar IBAN</p>);
    expect(misdeclaredWords()).toEqual(["null: Mostrar IBAN"]);
  });

  it("names a badge, a control and a heading that say nothing", () => {
    render(
      <>
        <StatusBadge variant="neutral" label={undefined as unknown as string} testId="badge" />
        <button data-testid="blank" />
        <h2>{""}</h2>
        <button aria-label="Mostrar IBAN" />
        <button aria-hidden="true" />
      </>,
    );
    expect(misdeclaredWords()).toEqual(["silent: badge", "silent: blank", "silent: H2"]);
  });
});
