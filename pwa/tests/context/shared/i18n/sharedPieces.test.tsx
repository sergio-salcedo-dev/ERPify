import type { ReactNode } from "react";
import { fireEvent, screen, within } from "@testing-library/react";
import { describe, expect, it } from "vitest";
import {
  CopyButton,
  FormField,
  ProblemDisplay,
  SLOT,
  SlottedMessage,
  Spinner,
} from "@/components/erpify";
import {
  Dialog,
  DialogContent,
  DialogDescription,
  DialogTitle,
  DialogTrigger,
} from "@/components/ui/dialog";
import { PasswordInput } from "@/components/ui/PasswordInput";
import { Locale } from "@/context/shared/i18n/domain/Locale";
import { SurfaceLanguage } from "@/context/shared/i18n/infrastructure/ui/SurfaceLanguage";
import { renderWithIntl } from "../../../_intl";

/**
 * A shared piece is mounted by pages that follow the reader and by pages still written in English. It speaks
 * the language of the page around it, in both directions: words in another language than their page's are read
 * aloud with the wrong rules.
 */
function Pieces(): ReactNode {
  return (
    <>
      <PasswordInput id="secret" data-testid="secret" />
      <FormField name="iban" label="IBAN" required>
        <input />
      </FormField>
      <CopyButton value="x" testId="copy" />
      <ProblemDisplay
        problem={{
          type: "conflict",
          title: "Stated by the API.",
          status: 409,
          instance: "i",
          "correlation-id": "c",
        }}
      />
      <Dialog>
        <DialogTrigger>open</DialogTrigger>
        <DialogContent>
          <DialogTitle>dialog</DialogTitle>
          <DialogDescription>text</DialogDescription>
        </DialogContent>
      </Dialog>
    </>
  );
}

const languageOf = (element: Element): string | null =>
  element.closest("[lang]")?.getAttribute("lang") ?? null;

function expectPiecesIn(words: { required: string; toggle: string; close: string }): HTMLElement {
  expect(screen.getByText(words.required)).toBeInTheDocument();
  expect(screen.getByRole("button", { name: words.toggle })).toBeInTheDocument();
  fireEvent.click(screen.getByText("open"));
  const dialog = screen.getByRole("dialog", { name: "dialog" });
  expect(within(dialog).getByRole("button", { name: words.close })).toBeInTheDocument();
  return dialog;
}

const ENGLISH = { required: "(required)", toggle: "Show/hide password", close: "Close" };
const SPANISH = {
  required: "(obligatorio)",
  toggle: "Mostrar u ocultar la contraseña",
  close: "Cerrar",
};

describe("a shared piece speaks the language of the page that mounts it", () => {
  it.each([
    [Locale.EN, ENGLISH],
    [Locale.ES, SPANISH],
  ])("the reader's (%s), where the page follows the reader", (reader, words) => {
    renderWithIntl(<Pieces />, reader);

    const dialog = expectPiecesIn(words);
    expect(languageOf(dialog)).toBeNull();
  });

  it("English on an English page, for a Spanish reader, its dialog declared English too", () => {
    renderWithIntl(
      <SurfaceLanguage lang="en">
        <Pieces />
      </SurfaceLanguage>,
      Locale.ES,
    );

    const dialog = expectPiecesIn(ENGLISH);
    expect(languageOf(dialog)).toBe("en");
  });

  it("declares the API's own words English inside a Spanish page", () => {
    renderWithIntl(<Pieces />, Locale.ES);

    expect(languageOf(screen.getByText("Stated by the API."))).toBe("en");
  });
});

describe("<Spinner>", () => {
  it("announces in the language of its page", () => {
    renderWithIntl(<Spinner />, Locale.ES);
    expect(document.body.textContent).not.toContain("Loading");
  });
});

describe("<SlottedMessage>", () => {
  it.each([
    [`Ask ${SLOT} first.`, "Ask Ada first."],
    [`${SLOT} was removed.`, "Ada was removed."],
    [`Removed: ${SLOT}`, "Removed: Ada"],
  ])("puts the element where the sentence wants it", (message, read) => {
    renderWithIntl(
      <p data-testid="sentence">
        <SlottedMessage message={message}>
          <b>Ada</b>
        </SlottedMessage>
      </p>,
    );

    expect(screen.getByTestId("sentence").textContent).toBe(read);
    expect(screen.getByText("Ada").tagName).toBe("B");
  });
});
