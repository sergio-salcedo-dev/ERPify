import { beforeEach, describe, expect, it, vi } from "vitest";
import { fireEvent, render, screen, waitFor } from "@testing-library/react";
import { BankAccountEvidenceSection } from "@/app/backoffice/bank-accounts/[id]/_components/BankAccountEvidenceSection";
import type { BankAccountEvidence } from "@/context/backoffice/bankaccount/domain/BankAccountEvidence";
import { HttpError } from "@/context/shared/http-client/domain/HttpError";

const ACCOUNT_ID = "0192aaaa-aaaa-7aaa-8aaa-000000000001";

const listRun = vi.hoisted(() => vi.fn());
const detachRun = vi.hoisted(() => vi.fn());
const attachRun = vi.hoisted(() => vi.fn());
vi.mock("@/context/shared/dependency-injection/infrastructure/Container", async () =>
  (await import("./_mocks")).containerMock({
    BackOfficeListBankAccountEvidence: { run: listRun },
    BackOfficeAttachBankAccountEvidence: { run: attachRun, retryAttach: vi.fn() },
    BackOfficeDetachBankAccountEvidence: { run: detachRun },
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

function httpError(type: string, status: number): HttpError {
  return new HttpError({
    type,
    title: "Server title",
    status,
    instance: "i",
    "correlation-id": "c",
  });
}

function renderSection(canDetach = true, canAttach = false) {
  return render(
    <BankAccountEvidenceSection
      accountId={ACCOUNT_ID}
      canAttach={canAttach}
      canDetach={canDetach}
      canDownload={false}
    />,
  );
}

async function openAndConfirm(): Promise<void> {
  fireEvent.click(
    await screen.findByTestId(`bank-accounts-detail__evidence-detach-${EVIDENCE.id}`),
  );
  fireEvent.click(await screen.findByTestId("bank-accounts-detail__evidence-detach-confirm"));
}

describe("BankAccountEvidenceSection — detach", () => {
  beforeEach(() => {
    vi.clearAllMocks();
  });

  it("offers Detach per row only to a caller who may detach", async () => {
    listRun.mockResolvedValue([EVIDENCE]);
    const { unmount } = renderSection(false);
    await screen.findByTestId(`bank-accounts-detail__evidence-item-${EVIDENCE.id}`);
    expect(
      screen.queryByTestId(`bank-accounts-detail__evidence-detach-${EVIDENCE.id}`),
    ).not.toBeInTheDocument();
    unmount();

    renderSection(true);
    const detach = await screen.findByTestId(
      `bank-accounts-detail__evidence-detach-${EVIDENCE.id}`,
    );
    expect(detach).toHaveAttribute("aria-label", "Detach");
    expect(detach).toHaveAttribute("title", expect.stringContaining("certificate.pdf"));
  });

  it("asks first, saying the document stays filed and is not erased, and cancelling detaches nothing", async () => {
    listRun.mockResolvedValue([EVIDENCE]);
    renderSection();

    fireEvent.click(
      await screen.findByTestId(`bank-accounts-detail__evidence-detach-${EVIDENCE.id}`),
    );
    expect(
      await screen.findByTestId("bank-accounts-detail__evidence-detach-message"),
    ).toHaveTextContent(
      /certificate\.pdf will no longer be evidence of this account\. The document stays filed and is not erased/,
    );
    fireEvent.click(screen.getByTestId("bank-accounts-detail__evidence-detach-cancel"));

    await waitFor(() =>
      expect(
        screen.queryByTestId("bank-accounts-detail__evidence-detach-dialog"),
      ).not.toBeInTheDocument(),
    );
    expect(detachRun).not.toHaveBeenCalled();
  });

  it("detaches the link by its id, closes the dialog and reloads the list", async () => {
    listRun.mockResolvedValueOnce([EVIDENCE]).mockResolvedValueOnce([]);
    detachRun.mockResolvedValue(undefined);
    renderSection();

    await openAndConfirm();

    await waitFor(() => expect(detachRun).toHaveBeenCalledWith(ACCOUNT_ID, EVIDENCE.id));
    expect(await screen.findByTestId("bank-accounts-detail__evidence-empty")).toBeVisible();
    expect(
      screen.queryByTestId("bank-accounts-detail__evidence-detach-dialog"),
    ).not.toBeInTheDocument();
    expect(toast.success).toHaveBeenCalledWith("Evidence detached", {
      description: "certificate.pdf",
    });
  });

  it("closes the dialog and reports an already-gone link in the persistent surface, in English", async () => {
    listRun.mockResolvedValueOnce([EVIDENCE]).mockResolvedValueOnce([]);
    detachRun.mockRejectedValue(httpError("bank-account-evidence-not-found", 404));
    renderSection();

    await openAndConfirm();

    const surface = await screen.findByTestId("bank-accounts-detail__evidence-detach-error");
    expect(surface).toHaveTextContent(
      "This evidence is no longer attached to the account. The list has been reloaded.",
    );
    expect(surface).not.toHaveTextContent("Server title");
    await waitFor(() => expect(surface).toHaveFocus());
    expect(
      screen.queryByTestId("bank-accounts-detail__evidence-detach-dialog"),
    ).not.toBeInTheDocument();
    await waitFor(() => expect(listRun).toHaveBeenCalledTimes(2));
  });

  it("names a vanished account", async () => {
    listRun.mockResolvedValue([EVIDENCE]);
    detachRun.mockRejectedValue(httpError("bank-account-not-found", 404));
    renderSection();

    await openAndConfirm();

    expect(
      await screen.findByTestId("bank-accounts-detail__evidence-detach-error"),
    ).toHaveTextContent("This account no longer exists. Reload the page.");
  });

  it("does not claim a lost answer failed", async () => {
    listRun.mockResolvedValue([EVIDENCE]);
    detachRun.mockRejectedValue(httpError("request-timeout", 0));
    renderSection();

    await openAndConfirm();

    expect(
      await screen.findByTestId("bank-accounts-detail__evidence-detach-error"),
    ).toHaveTextContent(/it is not known whether the evidence was detached/);
  });

  it("clears a detach failure once a new filing replaces the list it described", async () => {
    listRun.mockResolvedValue([EVIDENCE]);
    detachRun.mockRejectedValue(httpError("bank-account-evidence-not-found", 404));
    attachRun.mockResolvedValue(EVIDENCE);
    renderSection(true, true);

    await openAndConfirm();
    await screen.findByTestId("bank-accounts-detail__evidence-detach-error");

    fireEvent.change(screen.getByTestId("bank-accounts-detail__evidence-input"), {
      target: { files: [new File([new Uint8Array([1])], "cert.pdf", { type: "application/pdf" })] },
    });

    await waitFor(() => expect(attachRun).toHaveBeenCalled());
    await waitFor(() =>
      expect(
        screen.queryByTestId("bank-accounts-detail__evidence-detach-error"),
      ).not.toBeInTheDocument(),
    );
  });
});
