import { act, fireEvent, screen } from "@testing-library/react";
import { renderWithIntl } from "../../../_intl";
import { misdeclaredWords } from "../../../_spokenLanguage";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { Locale } from "@/context/shared/i18n/domain/Locale";
import { DocumentPreviewView } from "@/app/backoffice/documents/[id]/preview/_components/DocumentPreviewView";

const DOCUMENT_ID = "0190e9c2-7b5a-7d40-9c8f-2f9b5d3e1c01";
let search = "";
let routeId = DOCUMENT_ID;

vi.mock("next/navigation", () => ({
  useParams: () => ({ id: routeId }),
  useSearchParams: () => new URLSearchParams(search),
}));

function image(): HTMLImageElement {
  return screen.getByTestId("document-preview__page-image__image") as HTMLImageElement;
}

describe("DocumentPreviewView", () => {
  beforeEach(() => {
    search = "";
    routeId = DOCUMENT_ID;
  });

  it("reads the first page from the audited preview route, with a name that says what it shows", () => {
    renderWithIntl(<DocumentPreviewView />);

    expect(image()).toHaveAttribute("src", `/api/v1/documents/${DOCUMENT_ID}/preview/1`);
    expect(image()).toHaveAttribute("alt", "Page 1 of the document");
    expect(screen.getByRole("heading", { level: 1 })).toHaveTextContent("Document preview");
    expect(screen.getByTestId("document-preview__page")).toHaveTextContent("Page 1");
    expect(screen.queryByTestId("document-preview__unavailable")).not.toBeInTheDocument();
    expect(screen.queryByTestId("document-preview__previous")).not.toBeInTheDocument();
  });

  it("offers the next page only once this one has loaded, and the previous one past the first", () => {
    search = "page=2";
    renderWithIntl(<DocumentPreviewView />);

    expect(image()).toHaveAttribute("src", `/api/v1/documents/${DOCUMENT_ID}/preview/2`);
    expect(screen.queryByTestId("document-preview__next")).not.toBeInTheDocument();
    expect(screen.getByTestId("document-preview__previous")).toHaveAttribute(
      "href",
      `/backoffice/documents/${DOCUMENT_ID}/preview`,
    );

    fireEvent.load(image());

    expect(screen.getByTestId("document-preview__next")).toHaveAttribute(
      "href",
      `/backoffice/documents/${DOCUMENT_ID}/preview?page=3`,
    );
  });

  it("offers no page past the last previewed one", () => {
    search = "page=10";
    renderWithIntl(<DocumentPreviewView />);
    fireEvent.load(image());

    expect(screen.queryByTestId("document-preview__next")).not.toBeInTheDocument();
  });

  it("explains a page that cannot be shown, without a raw error, and asks again on demand", () => {
    renderWithIntl(<DocumentPreviewView />);
    fireEvent.error(image());

    const notice = screen.getByTestId("document-preview__unavailable");
    expect(notice).toHaveTextContent("This preview is not available right now.");
    expect(screen.getByRole("status").tagName).toBe("OUTPUT");
    expect(screen.queryByTestId("document-preview__next")).not.toBeInTheDocument();

    fireEvent.click(screen.getByTestId("document-preview__retry"));

    expect(image()).toHaveAttribute("src", `/api/v1/documents/${DOCUMENT_ID}/preview/1?attempt=1`);
    fireEvent.load(image());
    expect(screen.queryByTestId("document-preview__unavailable")).not.toBeInTheDocument();
    expect(screen.queryByTestId("document-preview__retry")).not.toBeInTheDocument();
  });

  it("has its live region in place before there is anything to announce", () => {
    renderWithIntl(<DocumentPreviewView />);
    const region = screen.getByRole("status");
    expect(region).toBeEmptyDOMElement();

    fireEvent.error(image());

    expect(screen.getByRole("status")).toBe(region);
    expect(region).toHaveTextContent("This preview is not available right now.");
  });

  describe("when the page takes its time", () => {
    beforeEach(() => vi.useFakeTimers());
    afterEach(() => vi.useRealTimers());

    it("says that it is on its way, on the screen and to a screen reader, until it arrives", () => {
      renderWithIntl(<DocumentPreviewView />);
      expect(screen.getByRole("status")).toBeEmptyDOMElement();

      act(() => vi.advanceTimersByTime(1000));

      expect(screen.getByRole("status")).toHaveTextContent("Preparing page 1…");
      expect(screen.getByTestId("document-preview__page-image__placeholder")).toHaveTextContent(
        "Preparing page 1…",
      );

      fireEvent.load(image());
      expect(screen.getByRole("status")).toBeEmptyDOMElement();
    });

    it("says it at the top of the page, which is all a short screen shows", () => {
      renderWithIntl(<DocumentPreviewView />);
      act(() => vi.advanceTimersByTime(1000));

      const placeholder = screen.getByTestId("document-preview__page-image__placeholder");
      expect(placeholder.firstElementChild).toHaveClass("self-start");
    });

    it("says it once on the screen when it is asked for again", () => {
      renderWithIntl(<DocumentPreviewView />);
      fireEvent.error(image());
      fireEvent.click(screen.getByTestId("document-preview__retry"));

      act(() => vi.advanceTimersByTime(1000));

      expect(screen.getByRole("status")).toHaveTextContent("Preparing page 1…");
      expect(screen.getByTestId("document-preview__page-image__placeholder")).not.toHaveTextContent(
        "Preparing",
      );
    });

    it("waits again before saying it of a page that was slow the last time", () => {
      const view = renderWithIntl(<DocumentPreviewView />);
      act(() => vi.advanceTimersByTime(1000));
      search = "page=2";
      view.rerender(<DocumentPreviewView />);
      search = "";
      view.rerender(<DocumentPreviewView />);

      expect(screen.getByRole("status")).toBeEmptyDOMElement();
      act(() => vi.advanceTimersByTime(1000));
      expect(screen.getByRole("status")).toHaveTextContent("Preparing page 1…");
    });

    it("says nothing of a page that arrived at once", () => {
      renderWithIntl(<DocumentPreviewView />);
      fireEvent.load(image());

      act(() => vi.advanceTimersByTime(1000));

      expect(screen.getByRole("status")).toBeEmptyDOMElement();
    });
  });

  it("keeps the focus on the retry button while it asks again, and says a second failure", () => {
    renderWithIntl(<DocumentPreviewView />);
    fireEvent.error(image());
    const retry = screen.getByTestId("document-preview__retry");
    retry.focus();

    fireEvent.click(retry);

    expect(retry).toHaveFocus();
    expect(retry).toHaveAttribute("aria-disabled", "true");
    expect(screen.getByRole("status")).toBeEmptyDOMElement();
    fireEvent.click(retry);
    expect(image()).toHaveAttribute("src", `/api/v1/documents/${DOCUMENT_ID}/preview/1?attempt=1`);

    fireEvent.error(image());

    expect(retry).toHaveFocus();
    expect(retry).toHaveAttribute("aria-disabled", "false");
    expect(screen.getByRole("status")).toHaveTextContent("This preview is not available");
  });

  it("moves the focus to the page title when the retry button leaves with it", () => {
    renderWithIntl(<DocumentPreviewView />);
    fireEvent.error(image());
    const retry = screen.getByTestId("document-preview__retry");
    retry.focus();
    fireEvent.click(retry);

    fireEvent.load(image());

    expect(screen.getByRole("heading", { level: 1 })).toHaveFocus();
  });

  it("falls back to the first page for a page the API has no preview for", () => {
    search = "page=11";
    renderWithIntl(<DocumentPreviewView />);

    expect(image()).toHaveAttribute("src", `/api/v1/documents/${DOCUMENT_ID}/preview/1`);
  });

  it("encodes the id from the route, so it cannot address another API path", () => {
    routeId = "../../me";
    renderWithIntl(<DocumentPreviewView />);

    expect(image()).toHaveAttribute("src", "/api/v1/documents/..%2F..%2Fme/preview/1");
  });
});

describe("DocumentPreviewView in Spanish", () => {
  beforeEach(() => {
    search = "page=2";
    routeId = DOCUMENT_ID;
    renderWithIntl(
      <div lang={Locale.ES}>
        <DocumentPreviewView />
      </div>,
      Locale.ES,
    );
  });

  it("names the page, its image and the ways to its neighbours", () => {
    fireEvent.load(image());

    expect(screen.getByRole("heading", { level: 1 })).toHaveTextContent(
      "Vista previa del documento",
    );
    expect(image()).toHaveAttribute("alt", "Página 2 del documento");
    expect(screen.getByRole("link", { name: "Página anterior" })).toHaveAttribute(
      "href",
      `/backoffice/documents/${DOCUMENT_ID}/preview`,
    );
    expect(screen.getByRole("link", { name: "Página siguiente" })).toHaveAttribute(
      "href",
      `/backoffice/documents/${DOCUMENT_ID}/preview?page=3`,
    );
    expect(misdeclaredWords()).toEqual([]);
  });

  it("explains a page that cannot be shown and offers to ask again", () => {
    fireEvent.error(image());

    expect(screen.getByRole("status")).toHaveTextContent(
      "Esta vista previa no está disponible en este momento.",
    );
    expect(misdeclaredWords()).toEqual([]);

    fireEvent.click(screen.getByRole("button", { name: "Reintentar" }));
    fireEvent.load(image());
    expect(screen.queryByTestId("document-preview__unavailable")).not.toBeInTheDocument();
  });
});
