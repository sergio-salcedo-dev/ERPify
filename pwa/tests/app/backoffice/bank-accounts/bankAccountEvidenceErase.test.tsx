import { beforeEach, describe, expect, it, vi } from "vitest";
import { fireEvent, screen, waitFor, within } from "@testing-library/react";
import { renderWithIntl } from "../../../_intl";
import { BankAccountEvidenceSection } from "@/app/backoffice/bank-accounts/[id]/_components/BankAccountEvidenceSection";
import type { BankAccountEvidence } from "@/context/backoffice/bankaccount/domain/BankAccountEvidence";
import { Locale } from "@/context/shared/i18n/domain/Locale";
import { HttpError } from "@/context/shared/http-client/domain/HttpError";

const ACCOUNT_ID = "0192aaaa-aaaa-7aaa-8aaa-000000000001";
const PASSWORD = "correct horse battery";

const listRun = vi.hoisted(() => vi.fn());
const attachRun = vi.hoisted(() => vi.fn());
const erase = vi.hoisted(() => vi.fn());
vi.mock("@/context/shared/dependency-injection/infrastructure/Container", async () =>
  (await import("./_mocks")).containerMock({
    BackOfficeListBankAccountEvidence: { run: listRun },
    BackOfficeAttachBankAccountEvidence: { run: attachRun, retryAttach: vi.fn() },
    DocumentEraser: { erase },
  }),
);

const toast = vi.hoisted(() => ({
  success: vi.fn(),
  error: vi.fn(),
  info: vi.fn(),
  warning: vi.fn(),
}));
vi.mock("@/context/shared/notification/infrastructure/Toast", () => ({ toastNotifier: toast }));

const EVIDENCE: BankAccountEvidence = {
  id: "0192cccc-cccc-7ccc-8ccc-000000000001",
  documentId: "0192bbbb-bbbb-7bbb-8bbb-000000000001",
  kind: "ownership-certificate",
  attachedAt: "2026-01-01T10:00:00Z",
  documentState: "ready",
  documentName: "certificate.pdf",
  documentSizeBytes: 1536,
};

const ERASED: BankAccountEvidence = {
  ...EVIDENCE,
  documentState: "erased",
  documentName: null,
  documentSizeBytes: null,
};

function httpError(type: string, status: number, detail?: string): HttpError {
  return new HttpError({
    type,
    title: "Server title",
    status,
    ...(detail === undefined ? {} : { detail }),
    instance: "i",
    "correlation-id": "c",
  });
}

function renderSection(canErase = true, canAttach = false, locale: Locale = Locale.EN) {
  return renderWithIntl(
    <BankAccountEvidenceSection
      accountId={ACCOUNT_ID}
      canAttach={canAttach}
      canErase={canErase}
      canDownload={false}
    />,
    locale,
  );
}

async function openAndSubmit(password = PASSWORD): Promise<void> {
  fireEvent.click(await screen.findByTestId(`bank-accounts-detail__evidence-erase-${EVIDENCE.id}`));
  fireEvent.change(await screen.findByTestId("bank-accounts-detail__evidence-erase-password"), {
    target: { value: password },
  });
  fireEvent.click(screen.getByTestId("bank-accounts-detail__evidence-erase-confirm"));
}

function dialogGone(): Promise<void> {
  return waitFor(() =>
    expect(
      screen.queryByTestId("bank-accounts-detail__evidence-erase-dialog"),
    ).not.toBeInTheDocument(),
  );
}

describe("BankAccountEvidenceSection — erase a document filed by mistake", () => {
  beforeEach(() => {
    vi.clearAllMocks();
  });

  it("offers Erase only to a caller who may erase, and never on an erased document", async () => {
    listRun.mockResolvedValue([EVIDENCE]);
    const { unmount } = renderSection(false);
    await screen.findByTestId(`bank-accounts-detail__evidence-item-${EVIDENCE.id}`);
    expect(
      screen.queryByTestId(`bank-accounts-detail__evidence-erase-${EVIDENCE.id}`),
    ).not.toBeInTheDocument();
    unmount();

    const second = renderSection(true);
    const button = await screen.findByTestId(`bank-accounts-detail__evidence-erase-${EVIDENCE.id}`);
    expect(button).toHaveAttribute("aria-label", "Erase");
    expect(button).toHaveAttribute(
      "title",
      "Erase certificate.pdf because it was filed by mistake",
    );
    second.unmount();

    listRun.mockResolvedValue([ERASED]);
    renderSection(true);
    await screen.findByTestId(`bank-accounts-detail__evidence-item-${EVIDENCE.id}`);
    expect(
      screen.queryByTestId(`bank-accounts-detail__evidence-erase-${EVIDENCE.id}`),
    ).not.toBeInTheDocument();
  });

  it("says the erasure is permanent, asks for the password through a PasswordInput, and cancelling erases nothing", async () => {
    listRun.mockResolvedValue([EVIDENCE]);
    renderSection();

    fireEvent.click(
      await screen.findByTestId(`bank-accounts-detail__evidence-erase-${EVIDENCE.id}`),
    );
    expect(
      await screen.findByTestId("bank-accounts-detail__evidence-erase-message"),
    ).toHaveTextContent(
      /certificate\.pdf will be erased for good and cannot be recovered.*filed by mistake.*file the right original on the correct account/,
    );
    const password = screen.getByTestId("bank-accounts-detail__evidence-erase-password");
    expect(password).toHaveAttribute("type", "password");
    expect(password).toHaveAttribute("autocomplete", "current-password");
    expect(
      screen.getByTestId("bank-accounts-detail__evidence-erase-password-toggle"),
    ).toBeInTheDocument();

    fireEvent.click(screen.getByTestId("bank-accounts-detail__evidence-erase-cancel"));
    await dialogGone();
    expect(erase).not.toHaveBeenCalled();
  });

  it("erases the document with the misfiling reason and the password, then toasts and reloads", async () => {
    listRun.mockResolvedValueOnce([EVIDENCE]).mockResolvedValueOnce([ERASED]);
    erase.mockResolvedValue(undefined);
    renderSection();

    await openAndSubmit();

    await waitFor(() =>
      expect(erase).toHaveBeenCalledWith(EVIDENCE.documentId, "uploaded_in_error", {
        currentPassword: PASSWORD,
      }),
    );
    await dialogGone();
    expect(toast.success).toHaveBeenCalledWith("Document erased", {
      description: "certificate.pdf",
    });
    expect(
      await screen.findByTestId(`bank-accounts-detail__evidence-state-${EVIDENCE.id}`),
    ).toHaveTextContent("Erased");
    expect(listRun).toHaveBeenCalledTimes(2);
    await waitFor(() => expect(screen.getByTestId("bank-accounts-detail__evidence")).toHaveFocus());
  });

  it("closes the dialog without waiting for the reload it starts", async () => {
    listRun.mockResolvedValueOnce([EVIDENCE]).mockReturnValueOnce(new Promise(() => {}));
    erase.mockResolvedValue(undefined);
    renderSection();

    await openAndSubmit();

    await dialogGone();
    expect(listRun).toHaveBeenCalledTimes(2);
  });

  it("names the confirm button by its visible label", async () => {
    listRun.mockResolvedValue([EVIDENCE]);
    renderSection();

    fireEvent.click(
      await screen.findByTestId(`bank-accounts-detail__evidence-erase-${EVIDENCE.id}`),
    );
    const confirm = await screen.findByTestId("bank-accounts-detail__evidence-erase-confirm");
    expect(confirm).toHaveAttribute("aria-label", "Erase permanently");
    expect(confirm).toHaveTextContent("Erase permanently");
  });

  it("keeps a wrong password on its field for another try, then erases", async () => {
    listRun.mockResolvedValue([EVIDENCE]);
    erase
      .mockRejectedValueOnce(
        httpError("invalid-current-password", 403, "The current password is incorrect."),
      )
      .mockResolvedValueOnce(undefined);
    renderSection();

    await openAndSubmit("wrong password");

    expect(await screen.findByText("The current password is incorrect.")).toBeVisible();
    expect(screen.getByTestId("bank-accounts-detail__evidence-erase-dialog")).toBeVisible();
    expect(
      screen.queryByTestId("bank-accounts-detail__evidence-erase-error"),
    ).not.toBeInTheDocument();
    expect(listRun).toHaveBeenCalledTimes(1);

    fireEvent.change(screen.getByTestId("bank-accounts-detail__evidence-erase-password"), {
      target: { value: PASSWORD },
    });
    fireEvent.click(screen.getByTestId("bank-accounts-detail__evidence-erase-confirm"));

    await waitFor(() =>
      expect(erase).toHaveBeenLastCalledWith(EVIDENCE.documentId, "uploaded_in_error", {
        currentPassword: PASSWORD,
      }),
    );
    await dialogGone();
  });

  it.each([
    [
      "erasure-ledger-unavailable",
      503,
      "The erasure could not be recorded, so nothing was erased. Try again.",
    ],
    ["erasure-outcome-unknown", 503, "It is not known whether the document was erased"],
    ["document-not-found", 404, "This document no longer exists. The list has been reloaded."],
    ["rate-limited", 429, "Too many password attempts."],
  ])(
    "closes the dialog and reports %s in the persistent surface, in English, and reloads",
    async (type, status, message) => {
      listRun.mockResolvedValue([EVIDENCE]);
      erase.mockRejectedValue(httpError(type, status));
      renderSection();

      await openAndSubmit();

      const surface = await screen.findByTestId("bank-accounts-detail__evidence-erase-error");
      expect(
        screen.queryByTestId("bank-accounts-detail__evidence-erase-dialog"),
      ).not.toBeInTheDocument();
      expect(surface).toHaveTextContent(message);
      expect(surface).not.toHaveTextContent("Server title");
      await waitFor(() => expect(surface).toHaveFocus());
      await dialogGone();
      await waitFor(() => expect(listRun).toHaveBeenCalledTimes(2));
      expect(toast.success).not.toHaveBeenCalled();
      expect(toast.error).toHaveBeenCalledWith(
        type === "erasure-outcome-unknown"
          ? "It is not known whether the document was erased — see error details"
          : "Couldn't erase the document — see error details",
      );
    },
  );

  it.each(
    ["network-error", "request-timeout"].flatMap((type) => [
      [
        type,
        Locale.EN,
        "It is not known whether the document was erased. The list has been reloaded; check the document before trying again.",
      ] as const,
      [
        type,
        Locale.ES,
        "No se sabe si el documento se ha borrado. La lista se ha recargado; comprueba el documento antes de volver a intentarlo.",
      ] as const,
    ]),
  )(
    "after a %s says in %s to check the document first, with no detail telling to try again",
    async (type, locale, title) => {
      const writeText = vi.fn().mockResolvedValue(undefined);
      vi.stubGlobal("navigator", { ...navigator, clipboard: { writeText } });
      listRun.mockResolvedValue([EVIDENCE]);
      erase.mockRejectedValue(httpError(type, 0, "Check your connection and try again."));
      renderSection(true, false, locale);

      await openAndSubmit();

      const surface = await screen.findByTestId("bank-accounts-detail__evidence-erase-error");
      expect(within(surface).getByTestId("problem-display__title")).toHaveTextContent(title);
      expect(within(surface).getByTestId("problem-display__title")).toHaveAttribute("lang", locale);
      expect(within(surface).queryByTestId("problem-display__detail")).not.toBeInTheDocument();
      fireEvent.click(
        within(surface).getByTestId("bank-accounts-detail__evidence-erase-error__copy-message"),
      );
      await waitFor(() => expect(writeText).toHaveBeenCalledWith(title));
      vi.unstubAllGlobals();
    },
  );

  it("keeps the API's detail under the section's title when the outcome is known", async () => {
    listRun.mockResolvedValue([EVIDENCE]);
    erase.mockRejectedValue(httpError("document-not-found", 404, "Said by the API."));
    renderSection(true, false, Locale.ES);

    await openAndSubmit();

    const surface = await screen.findByTestId("bank-accounts-detail__evidence-erase-error");
    const detail = within(surface).getByTestId("problem-display__detail");
    expect(detail).toHaveTextContent("Said by the API.");
    expect(detail).toHaveAttribute("lang", "en");
  });

  it("clears an erase failure once a new filing replaces the list it described", async () => {
    listRun.mockResolvedValue([EVIDENCE]);
    erase.mockRejectedValue(httpError("erasure-ledger-unavailable", 503));
    attachRun.mockResolvedValue(EVIDENCE);
    renderSection(true, true);

    await openAndSubmit();
    await screen.findByTestId("bank-accounts-detail__evidence-erase-error");

    fireEvent.change(screen.getByTestId("bank-accounts-detail__evidence-input"), {
      target: { files: [new File([new Uint8Array([1])], "cert.pdf", { type: "application/pdf" })] },
    });

    await waitFor(() => expect(attachRun).toHaveBeenCalled());
    await waitFor(() =>
      expect(
        screen.queryByTestId("bank-accounts-detail__evidence-erase-error"),
      ).not.toBeInTheDocument(),
    );
  });
});
