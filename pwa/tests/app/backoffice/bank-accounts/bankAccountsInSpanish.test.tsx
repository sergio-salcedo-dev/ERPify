import type { ReactElement } from "react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { fireEvent, screen, waitFor } from "@testing-library/react";
import { renderWithIntl } from "../../../_intl";
import { languageOf, misdeclaredWords } from "../../../_spokenLanguage";
import BankAccountEditPage from "@/app/backoffice/bank-accounts/[id]/edit/page";
import BankAccountDetailPage from "@/app/backoffice/bank-accounts/[id]/page";
import BankAccountsListPage from "@/app/backoffice/bank-accounts/page";
import { BankAccount } from "@/context/backoffice/bankaccount/domain/BankAccount";
import {
  EvidenceAttachFailure,
  EvidenceAttachStage,
} from "@/context/backoffice/bankaccount/application/AttachBankAccountEvidence";
import {
  EVIDENCE_DOCUMENT_STATES,
  type BankAccountEvidence,
} from "@/context/backoffice/bankaccount/domain/BankAccountEvidence";
import { HttpError } from "@/context/shared/http-client/domain/HttpError";
import { Permission } from "@/context/shared/access/domain/Permission";
import { Locale } from "@/context/shared/i18n/domain/Locale";
import { ACME_CHECKING, BETA_RESERVE, resourcePage } from "./_fixtures";

const ACCOUNT = BankAccount.fromPrimitives({
  ...ACME_CHECKING,
  status: "CLOSED",
  createdAt: "2026-01-01T10:00:00Z",
  updatedAt: "2026-02-01T10:00:00Z",
});

const READY: BankAccountEvidence = {
  id: "0192cccc-cccc-7ccc-8ccc-000000000001",
  documentId: "0192bbbb-bbbb-7bbb-8bbb-000000000001",
  kind: "ownership-certificate",
  attachedAt: "2026-01-01T10:00:00Z",
  documentState: "ready",
  documentName: "certificate.pdf",
  documentSizeBytes: 1536,
};

/** What the tests put on screen themselves, and the dates, sizes and figures the formatters write. */
const DATA = [
  "Acme Savings",
  "ACME",
  "Beta Bank",
  "BETA",
  "Alice Holder",
  "Bob Holder",
  "Payroll",
  "CAIXESBBXXX",
  "EUR",
  "certificate.pdf",
  /^[A-Z]{2}•• ···· \d{4}$/,
  /^[0-9a-f-]{36}$/,
  /^hace /,
  /^\d{1,2}.*202\d/,
  /^[\d,]+ (B|KB|MB)$/,
  /^[A-Z]{1,2}$/,
  /^HTTP \d+$/,
  "c",
  /^(about:blank|unhandled-exception|erasure-ledger-unavailable|bank-account-has-live-evidence)$/,
  /^(network-error|validation-failed)$/,
];

const params = vi.hoisted(() => ({ id: "aaaaaaaa-aaaa-4aaa-8aaa-000000000001" }));
vi.mock("next/navigation", async () => (await import("./_mocks")).routerMock({}, params));

const spies = vi.hoisted(() => ({
  search: vi.fn(),
  find: vi.fn(),
  deleteAccount: vi.fn(),
  listEvidence: vi.fn(),
  attach: vi.fn(),
  erase: vi.fn(),
}));
vi.mock("@/context/shared/dependency-injection/infrastructure/Container", async () =>
  (await import("./_mocks")).containerMock({
    BackOfficeBankAccountCrudRepository: { search: spies.search },
    BackOfficeFindBankAccount: { run: spies.find },
    BackOfficeDeleteBankAccount: { run: spies.deleteAccount },
    BackOfficeListBankAccountEvidence: { run: spies.listEvidence },
    BackOfficeAttachBankAccountEvidence: { run: spies.attach, retryAttach: vi.fn() },
    DocumentEraser: { erase: spies.erase },
  }),
);

const toast = vi.hoisted(() => ({
  success: vi.fn(),
  error: vi.fn(),
  info: vi.fn(),
  warning: vi.fn(),
}));
vi.mock("@/context/shared/notification/infrastructure/Toast", () => ({ toastNotifier: toast }));

const HELD = vi.hoisted((): string[] => []);
vi.mock("@/context/shared/access/application/useCan", async () =>
  (await import("./_mocks")).useCanMock(HELD),
);
vi.mock("@/context/backoffice/bankaccount/infrastructure/bankAccountRealtime", async () =>
  (await import("./_mocks")).bankAccountRealtimeMock(),
);

function renderInSpanish(page: ReactElement): void {
  renderWithIntl(page, Locale.ES);
}

function refusal(type: string, status: number, extra: Record<string, unknown> = {}): HttpError {
  return new HttpError({
    type,
    title: "Server title",
    status,
    detail: "Server detail.",
    instance: "i",
    "correlation-id": "c",
    ...extra,
  });
}

beforeEach(() => {
  vi.clearAllMocks();
  localStorage.clear();
  document.documentElement.lang = Locale.ES;
  HELD.splice(
    0,
    HELD.length,
    Permission.BANK_ACCOUNT_READ_EVIDENCE,
    Permission.BANK_ACCOUNT_ATTACH_EVIDENCE,
    Permission.DOCUMENT_WRITE,
    Permission.DOCUMENT_ERASE,
    Permission.DOCUMENT_DOWNLOAD,
  );
  spies.search.mockResolvedValue(resourcePage([ACME_CHECKING, BETA_RESERVE], { count: 2 }));
  spies.find.mockResolvedValue(ACCOUNT);
  spies.listEvidence.mockResolvedValue([READY]);
});

afterEach(() => {
  document.documentElement.removeAttribute("lang");
});

describe("the bank accounts list in a Spanish document", () => {
  it("speaks Spanish on the table, the filters, the lookup, the cards and the selection", async () => {
    renderInSpanish(<BankAccountsListPage />);
    expect(await screen.findByRole("heading", { level: 1 })).toHaveTextContent("Cuentas bancarias");
    await waitFor(() => expect(screen.getAllByText("Alice Holder").length).toBeGreaterThan(0));
    expect(misdeclaredWords(DATA)).toEqual([]);

    fireEvent.change(screen.getByTestId("bank-accounts-iban-lookup__input"), {
      target: { value: "nope" },
    });
    fireEvent.click(screen.getByTestId("bank-accounts-iban-lookup__submit"));
    expect(await screen.findByText("Introduce un IBAN válido.")).toBeInTheDocument();

    fireEvent.click(screen.getByTestId("bank-accounts-list__view-toggle-cards"));
    fireEvent.click(await screen.findByTestId(`bank-accounts-cards__select-${ACME_CHECKING.id}`));
    expect(languageOf(await screen.findByTestId("bank-accounts-list__bulk-delete"))).toBe("es");
    expect(misdeclaredWords(DATA)).toEqual([]);
  });

  it.each([
    ["no accounts", () => spies.search.mockResolvedValue(resourcePage([]))],
    ["a failure", () => spies.search.mockRejectedValue(refusal("unhandled-exception", 500))],
  ])("speaks Spanish on %s", async (_case, arrange) => {
    arrange();
    renderInSpanish(<BankAccountsListPage />);
    await waitFor(() =>
      expect(screen.getByTestId("bank-accounts-list")).toHaveAttribute(
        "data-state",
        expect.stringMatching(/empty|error/),
      ),
    );
    expect(misdeclaredWords(DATA)).toEqual([]);
  });
});

describe("a bank account in a Spanish document", () => {
  it("speaks Spanish on the detail, and leads to the edit form", async () => {
    renderInSpanish(<BankAccountDetailPage />);
    await screen.findByTestId(`bank-accounts-detail__evidence-item-${READY.id}`);

    expect(screen.getByTestId("bank-accounts-detail__status")).toHaveTextContent("Cerrada");
    const edit = screen.getByTestId("bank-accounts-detail__edit-button");
    expect(edit).toHaveTextContent("Editar");
    expect(edit).toHaveAttribute("href", `/backoffice/bank-accounts/${ACCOUNT.id}/edit`);
    expect(misdeclaredWords(DATA)).toEqual([]);
  });

  it.each([
    [
      Locale.ES,
      [
        "Recibido",
        "Analizando",
        "Listo",
        "En cuarentena",
        "Análisis fallido",
        "Borrado",
        "Desconocido",
      ],
    ],
    [
      Locale.EN,
      ["Received", "Scanning", "Ready", "Quarantined", "Scan failed", "Erased", "Unknown"],
    ],
  ])("names in %s every state a document can be in, and one it does not know", async (...row) => {
    const [locale, labels] = row;
    document.documentElement.lang = locale;
    const documents: BankAccountEvidence[] = [...EVIDENCE_DOCUMENT_STATES, null].map(
      (documentState, index) => ({
        ...READY,
        id: `0192cccc-cccc-7ccc-8ccc-00000000000${index}`,
        documentState,
      }),
    );
    spies.listEvidence.mockResolvedValue(documents);
    renderWithIntl(<BankAccountDetailPage />, locale);
    await screen.findByTestId("bank-accounts-detail__evidence-list");

    const shown = documents.map(
      ({ id }) => screen.getByTestId(`bank-accounts-detail__evidence-state-${id}`).textContent,
    );
    expect(shown).toEqual(labels);
    if (locale === Locale.ES) expect(misdeclaredWords(DATA)).toEqual([]);
  });

  it("speaks Spanish when the account holds no evidence", async () => {
    spies.listEvidence.mockResolvedValue([]);
    renderInSpanish(<BankAccountDetailPage />);
    await screen.findByTestId("bank-accounts-detail__evidence-empty");
    expect(misdeclaredWords(DATA)).toEqual([]);
  });

  it("asks for an erasure in Spanish, names the document in the sentence, and says what failed", async () => {
    spies.erase.mockRejectedValue(refusal("erasure-ledger-unavailable", 503));
    renderInSpanish(<BankAccountDetailPage />);
    fireEvent.click(await screen.findByTestId(`bank-accounts-detail__evidence-erase-${READY.id}`));

    const message = await screen.findByTestId("bank-accounts-detail__evidence-erase-message");
    expect(message).toHaveTextContent(/^certificate\.pdf se borrará/);
    expect(misdeclaredWords(DATA)).toEqual([]);

    fireEvent.change(screen.getByTestId("bank-accounts-detail__evidence-erase-password"), {
      target: { value: "correct horse battery" },
    });
    fireEvent.click(screen.getByTestId("bank-accounts-detail__evidence-erase-confirm"));
    const title = await screen.findByText(/No se ha podido registrar el borrado/);
    expect(languageOf(title)).toBe("es");
    expect(languageOf(screen.getByText("Server detail."))).toBe("en");
    expect(misdeclaredWords(DATA)).toEqual([]);
  });

  it("says in Spanish what an attach that failed left, and offers to repeat it", async () => {
    const cause = refusal("network-error", 0, {
      violations: [{ field: "documentId", message: "This value is not valid." }],
    });
    spies.attach.mockRejectedValue(
      new EvidenceAttachFailure(EvidenceAttachStage.ATTACH, cause, true, READY.documentId),
    );
    renderInSpanish(<BankAccountDetailPage />);
    fireEvent.change(await screen.findByTestId("bank-accounts-detail__evidence-input"), {
      target: { files: [new File(["x"], "certificate.pdf")] },
    });

    const surface = await screen.findByTestId("bank-accounts-detail__evidence-attach-error");
    expect(surface).toHaveTextContent("Se ha perdido la conexión con el servidor.");
    expect(surface).toHaveTextContent("«certificate.pdf» se ha archivado como documento");
    expect(languageOf(screen.getByText(/This value is not valid/))).toBe("en");
    expect(misdeclaredWords(DATA)).toEqual([]);
  });

  it("says in Spanish why an account with live evidence is not deleted", async () => {
    spies.deleteAccount.mockRejectedValue(
      refusal("bank-account-has-live-evidence", 409, { liveDocuments: 2 }),
    );
    renderInSpanish(<BankAccountDetailPage />);
    fireEvent.click(await screen.findByTestId("bank-accounts-detail__delete-button"));
    fireEvent.click(await screen.findByTestId("bank-accounts-detail__delete-confirm"));

    const surface = await screen.findByTestId("bank-accounts-detail__delete-error");
    expect(surface).toHaveTextContent("2 documentos justificativos sin borrar");
    expect(surface).toHaveTextContent("solo puede hacerlo un administrador desde Documentos");
    expect(misdeclaredWords(DATA)).toEqual([]);
  });

  it("keeps the confirming button Spanish while an erasure is on its way", async () => {
    spies.erase.mockReturnValue(new Promise(() => {}));
    renderInSpanish(<BankAccountDetailPage />);
    fireEvent.click(await screen.findByTestId(`bank-accounts-detail__evidence-erase-${READY.id}`));
    fireEvent.change(await screen.findByTestId("bank-accounts-detail__evidence-erase-password"), {
      target: { value: "correct horse battery" },
    });
    const confirm = screen.getByTestId("bank-accounts-detail__evidence-erase-confirm");
    fireEvent.click(confirm);

    expect(languageOf(await screen.findByText("Procesando…"))).toBe("es");
    expect(confirm).toHaveAccessibleName("Borrar definitivamente");
    expect(languageOf(confirm)).toBe("es");
    expect(misdeclaredWords(DATA)).toEqual([]);
  });

  it.each([
    ["the detail", <BankAccountDetailPage key="detail" />, "bank-accounts-detail__error"],
    ["the edit page", <BankAccountEditPage key="edit" />, "bank-account-edit__error"],
  ])("tells a failure of the page itself in Spanish on %s", async (_case, page, testId) => {
    spies.find.mockRejectedValue(new Error("x is not a function"));
    renderInSpanish(page);
    expect(await screen.findByTestId(testId)).toHaveTextContent("Error inesperado");
    expect(screen.queryByText(/is not a function/)).not.toBeInTheDocument();
    expect(misdeclaredWords(DATA)).toEqual([]);
  });

  it("tells a failure of the page itself in Spanish where the documents are listed", async () => {
    spies.listEvidence.mockRejectedValue(new Error("x is not a function"));
    renderInSpanish(<BankAccountDetailPage />);
    expect(await screen.findByTestId("bank-accounts-detail__evidence-error")).toHaveTextContent(
      "Error inesperado",
    );
    expect(misdeclaredWords(DATA)).toEqual([]);
  });

  it("refuses a file in Spanish before sending it", async () => {
    renderInSpanish(<BankAccountDetailPage />);
    fireEvent.change(await screen.findByTestId("bank-accounts-detail__evidence-input"), {
      target: { files: [new File([], "vacio.pdf")] },
    });
    const refused = await screen.findByTestId("bank-accounts-detail__evidence-refusal");
    expect(refused).toHaveTextContent(/está vacío/);
    expect(spies.attach).not.toHaveBeenCalled();
    expect(misdeclaredWords([...DATA, "vacio.pdf"])).toEqual([]);
  });

  it("speaks Spanish on the edit page", async () => {
    renderInSpanish(<BankAccountEditPage />);
    expect(await screen.findByTestId("bank-account-form__submit")).toHaveTextContent(
      "Guardar cambios",
    );
    expect(misdeclaredWords(DATA)).toEqual([]);
  });

  it("speaks Spanish when the account is not found", async () => {
    spies.find.mockRejectedValue(refusal("bank-account-not-found", 404));
    renderInSpanish(<BankAccountDetailPage />);
    await screen.findByTestId("bank-accounts-detail__not-found");
    expect(misdeclaredWords(DATA)).toEqual([]);
  });
});
