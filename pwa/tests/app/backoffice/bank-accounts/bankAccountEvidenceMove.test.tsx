import { beforeEach, describe, expect, it, vi } from "vitest";
import { fireEvent, render, screen, waitFor } from "@testing-library/react";
import { BankAccountEvidenceSection } from "@/app/backoffice/bank-accounts/[id]/_components/BankAccountEvidenceSection";
import type { BankAccountEvidence } from "@/context/backoffice/bankaccount/domain/BankAccountEvidence";
import type { BankAccountCollectionRow } from "@/context/backoffice/bankaccount/domain/BankAccountCollectionRow";
import { HttpError } from "@/context/shared/http-client/domain/HttpError";

const ACCOUNT_ID = "0192aaaa-aaaa-7aaa-8aaa-000000000001";
const TARGET_ID = "0192aaaa-aaaa-7aaa-8aaa-000000000002";
const TARGET_IBAN = "DE89370400440532013000";

const listRun = vi.hoisted(() => vi.fn());
const moveRun = vi.hoisted(() => vi.fn());
const attachRun = vi.hoisted(() => vi.fn());
const lookupRun = vi.hoisted(() => vi.fn());
vi.mock("@/context/shared/dependency-injection/infrastructure/Container", async () =>
  (await import("./_mocks")).containerMock({
    BackOfficeListBankAccountEvidence: { run: listRun },
    BackOfficeAttachBankAccountEvidence: { run: attachRun, retryAttach: vi.fn() },
    BackOfficeMoveBankAccountEvidence: { run: moveRun },
    BackOfficeLookupBankAccountByIban: { run: lookupRun },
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

function row(id: string): BankAccountCollectionRow {
  return {
    id,
    bankId: "0192dddd-dddd-7ddd-8ddd-000000000001",
    bankName: "JPMorgan Chase",
    bankShortName: "JPM",
    holderName: "Globex Corporation",
    iban: TARGET_IBAN,
    bic: null,
    alias: null,
    currency: "EUR",
    status: "ACTIVE",
  };
}

function httpError(type: string, status: number): HttpError {
  return new HttpError({
    type,
    title: "Server title",
    status,
    instance: "i",
    "correlation-id": "c",
  });
}

function renderSection(canMove = true, canAttach = false) {
  return render(
    <BankAccountEvidenceSection
      accountId={ACCOUNT_ID}
      canAttach={canAttach}
      canMove={canMove}
      canDownload={false}
    />,
  );
}

async function openAndLookUp(): Promise<void> {
  fireEvent.click(await screen.findByTestId(`bank-accounts-detail__evidence-move-${EVIDENCE.id}`));
  fireEvent.change(await screen.findByTestId("bank-accounts-detail__evidence-move-iban"), {
    target: { value: TARGET_IBAN },
  });
  fireEvent.click(screen.getByTestId("bank-accounts-detail__evidence-move-find"));
}

async function openAndConfirm(): Promise<void> {
  lookupRun.mockResolvedValue(row(TARGET_ID));
  await openAndLookUp();
  fireEvent.click(await screen.findByTestId("bank-accounts-detail__evidence-move-confirm"));
}

describe("BankAccountEvidenceSection — move", () => {
  beforeEach(() => {
    vi.clearAllMocks();
  });

  it("offers Move per row only to a caller who may move evidence", async () => {
    listRun.mockResolvedValue([EVIDENCE]);
    const { unmount } = renderSection(false);
    await screen.findByTestId(`bank-accounts-detail__evidence-item-${EVIDENCE.id}`);
    expect(
      screen.queryByTestId(`bank-accounts-detail__evidence-move-${EVIDENCE.id}`),
    ).not.toBeInTheDocument();
    unmount();

    renderSection(true);
    const move = await screen.findByTestId(`bank-accounts-detail__evidence-move-${EVIDENCE.id}`);
    expect(move).toHaveAttribute("aria-label", "Move");
    expect(move).toHaveAttribute("title", "Move certificate.pdf to another account");
  });

  it("says the document does not change, and cancelling moves nothing", async () => {
    listRun.mockResolvedValue([EVIDENCE]);
    renderSection();

    fireEvent.click(
      await screen.findByTestId(`bank-accounts-detail__evidence-move-${EVIDENCE.id}`),
    );
    expect(
      await screen.findByTestId("bank-accounts-detail__evidence-move-message"),
    ).toHaveTextContent(/The document itself does not change and is not erased/);
    fireEvent.click(screen.getByTestId("bank-accounts-detail__evidence-move-cancel"));

    await waitFor(() =>
      expect(
        screen.queryByTestId("bank-accounts-detail__evidence-move-dialog"),
      ).not.toBeInTheDocument(),
    );
    expect(moveRun).not.toHaveBeenCalled();
    expect(lookupRun).not.toHaveBeenCalled();
  });

  it("looks the account up by IBAN, shows it masked, and moves the link onto it", async () => {
    listRun.mockResolvedValueOnce([EVIDENCE]).mockResolvedValueOnce([]);
    lookupRun.mockResolvedValue(row(TARGET_ID));
    moveRun.mockResolvedValue(undefined);
    renderSection();

    await openAndLookUp();

    await waitFor(() => expect(lookupRun).toHaveBeenCalledWith(TARGET_IBAN));
    const found = await screen.findByTestId("bank-accounts-detail__evidence-move-found");
    expect(found).toHaveTextContent("Globex Corporation");
    expect(found).toHaveTextContent("JPMorgan Chase");
    expect(found).toHaveTextContent("3000");
    expect(found).not.toHaveTextContent(TARGET_IBAN);

    fireEvent.click(screen.getByTestId("bank-accounts-detail__evidence-move-confirm"));

    await waitFor(() => expect(moveRun).toHaveBeenCalledWith(ACCOUNT_ID, EVIDENCE.id, TARGET_ID));
    expect(await screen.findByTestId("bank-accounts-detail__evidence-empty")).toBeVisible();
    await waitFor(() =>
      expect(
        screen.queryByTestId("bank-accounts-detail__evidence-move-dialog"),
      ).not.toBeInTheDocument(),
    );
    expect(toast.success).toHaveBeenCalledWith("Evidence moved", {
      description: "certificate.pdf",
    });
  });

  it("says inline that no account has that IBAN, without a failure surface", async () => {
    listRun.mockResolvedValue([EVIDENCE]);
    lookupRun.mockRejectedValue(httpError("bank-account-not-found", 404));
    renderSection();

    await openAndLookUp();

    expect(
      await screen.findByTestId("bank-accounts-detail__evidence-move-not-found"),
    ).toHaveTextContent("No account has that IBAN.");
    expect(
      screen.queryByTestId("bank-accounts-detail__evidence-move-lookup-error"),
    ).not.toBeInTheDocument();
    expect(
      screen.queryByTestId("bank-accounts-detail__evidence-move-confirm"),
    ).not.toBeInTheDocument();
    expect(moveRun).not.toHaveBeenCalled();
  });

  it("offers no confirm when the account found is this one", async () => {
    listRun.mockResolvedValue([EVIDENCE]);
    lookupRun.mockResolvedValue(row(ACCOUNT_ID));
    renderSection();

    await openAndLookUp();

    expect(
      await screen.findByTestId("bank-accounts-detail__evidence-move-same-account"),
    ).toHaveTextContent("This evidence is already on this account.");
    expect(
      screen.queryByTestId("bank-accounts-detail__evidence-move-confirm"),
    ).not.toBeInTheDocument();

    fireEvent.click(screen.getByTestId("bank-accounts-detail__evidence-move-back"));
    expect(await screen.findByTestId("bank-accounts-detail__evidence-move-iban")).toBeVisible();
    expect(moveRun).not.toHaveBeenCalled();
  });

  it("closes the dialog and reports a link already moved in the persistent surface, in English", async () => {
    listRun.mockResolvedValueOnce([EVIDENCE]).mockResolvedValueOnce([]);
    moveRun.mockRejectedValue(httpError("bank-account-evidence-not-found", 404));
    renderSection();

    await openAndConfirm();

    const surface = await screen.findByTestId("bank-accounts-detail__evidence-move-error");
    expect(surface).toHaveTextContent(
      "This evidence is no longer on this account. The list has been reloaded.",
    );
    expect(surface).not.toHaveTextContent("Server title");
    await waitFor(() => expect(surface).toHaveFocus());
    await waitFor(() =>
      expect(
        screen.queryByTestId("bank-accounts-detail__evidence-move-dialog"),
      ).not.toBeInTheDocument(),
    );
    await waitFor(() => expect(listRun).toHaveBeenCalledTimes(2));
  });

  it("names a target account that no longer exists", async () => {
    listRun.mockResolvedValue([EVIDENCE]);
    moveRun.mockRejectedValue(httpError("bank-account-evidence-target-not-found", 422));
    renderSection();

    await openAndConfirm();

    expect(
      await screen.findByTestId("bank-accounts-detail__evidence-move-error"),
    ).toHaveTextContent("The account to move it to no longer exists. Look it up again.");
  });

  it("does not claim a lost answer failed", async () => {
    listRun.mockResolvedValue([EVIDENCE]);
    moveRun.mockRejectedValue(httpError("request-timeout", 0));
    renderSection();

    await openAndConfirm();

    expect(
      await screen.findByTestId("bank-accounts-detail__evidence-move-error"),
    ).toHaveTextContent(/it is not known whether the evidence was moved/);
  });

  it("clears a move failure once a new filing replaces the list it described", async () => {
    listRun.mockResolvedValue([EVIDENCE]);
    moveRun.mockRejectedValue(httpError("bank-account-evidence-not-found", 404));
    attachRun.mockResolvedValue(EVIDENCE);
    renderSection(true, true);

    await openAndConfirm();
    await screen.findByTestId("bank-accounts-detail__evidence-move-error");

    fireEvent.change(screen.getByTestId("bank-accounts-detail__evidence-input"), {
      target: { files: [new File([new Uint8Array([1])], "cert.pdf", { type: "application/pdf" })] },
    });

    await waitFor(() => expect(attachRun).toHaveBeenCalled());
    await waitFor(() =>
      expect(
        screen.queryByTestId("bank-accounts-detail__evidence-move-error"),
      ).not.toBeInTheDocument(),
    );
  });
});
