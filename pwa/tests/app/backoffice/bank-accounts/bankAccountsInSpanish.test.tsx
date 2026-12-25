import type { ReactElement } from "react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { fireEvent, screen, waitFor } from "@testing-library/react";
import { renderWithIntl } from "../../../_intl";
import { languageOf, misdeclaredWords } from "../../../_spokenLanguage";
import BankAccountEditPage from "@/app/backoffice/bank-accounts/[id]/edit/page";
import BankAccountDetailPage from "@/app/backoffice/bank-accounts/[id]/page";
import BankAccountsListPage from "@/app/backoffice/bank-accounts/page";
import { BankAccount } from "@/context/backoffice/bankaccount/domain/BankAccount";
import type { BankAccountEvidence } from "@/context/backoffice/bankaccount/domain/BankAccountEvidence";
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
  /^(unhandled-exception|erasure-ledger-unavailable)$/,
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
    expect(languageOf(await screen.findByTestId("bank-accounts-list__bulk-delete"))).toBe("en");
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

  it("speaks Spanish on every state an evidence document can be in, and on none", async () => {
    const states = ["received", "inspecting", "ready", "quarantined", "erased", "unknown"] as const;
    spies.listEvidence.mockResolvedValue(
      states.map((documentState, index) => ({
        ...READY,
        id: `0192cccc-cccc-7ccc-8ccc-00000000000${index}`,
        documentState,
      })),
    );
    renderInSpanish(<BankAccountDetailPage />);
    await screen.findByTestId("bank-accounts-detail__evidence-list");
    expect(misdeclaredWords(DATA)).toEqual([]);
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
