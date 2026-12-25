import { answeredInSpanish } from "../../../_answeredInSpanish";
import type { ReactElement } from "react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { fireEvent, screen, waitFor, within } from "@testing-library/react";
import { renderWithIntl } from "../../../_intl";
import { speak } from "../../../_intlServer";
import { languageOf, misdeclaredWords } from "../../../_spokenLanguage";
import BankDetailPage from "@/app/backoffice/banks/[id]/page";
import EditBankPage from "@/app/backoffice/banks/[id]/edit/page";
import BankAccountsOfBankPage from "@/app/backoffice/banks/[id]/accounts/page";
import EditAccountOfBankPage from "@/app/backoffice/banks/[id]/accounts/[accountId]/edit/page";
import NewAccountOfBankPage from "@/app/backoffice/banks/[id]/accounts/new/page";
import NewBankPage from "@/app/backoffice/banks/new/page";
import BanksListPage from "@/app/backoffice/banks/page";
import { BankForm } from "@/app/backoffice/banks/_components/BankForm";
import { BankAccountForm } from "@/app/backoffice/banks/[id]/accounts/_components/BankAccountForm";
import { Bank } from "@/context/backoffice/bank/domain/Bank";
import { BankSchema } from "@/context/backoffice/bank/application/schemas/BankSchema";
import { BankAccount } from "@/context/backoffice/bankaccount/domain/BankAccount";
import { BankAccountSchema } from "@/context/backoffice/bankaccount/application/schemas/BankAccountSchema";
import { HttpError } from "@/context/shared/http-client/domain/HttpError";
import { Locale } from "@/context/shared/i18n/domain/Locale";
import { toastNotifier } from "@/context/shared/notification/infrastructure/Toast";
import { PersistenceAction } from "@/context/shared/view-state/domain/ViewState";
import { ACME, BETA, searchPage } from "./_fixtures";
import { openRowDeleteItem } from "./_interactions";
import { BANK_WRITER, WithSession } from "./_session";

const ACCOUNT_ID = "aaaaaaaa-aaaa-4aaa-8aaa-000000000001";
const HELD_BANK = Bank.fromPrimitives({ ...ACME, accountCount: 2 });
const ACCOUNT = BankAccount.fromPrimitives({
  id: ACCOUNT_ID,
  holderName: "Alice Holder",
  iban: "ES9121000418450200051332",
  bic: "CAIXESBBXXX",
  alias: "Payroll",
  currency: "EUR",
  status: "ACTIVE",
  bankId: ACME.id,
  createdAt: "2026-01-01T10:00:00Z",
  updatedAt: "2026-02-01T10:00:00Z",
});

/** What the tests put on screen themselves, and the dates and figures the formatters write. */
const DATA = [
  "Acme Savings",
  "ACME",
  "Beta Bank",
  "BETA",
  "Alice Holder",
  "Payroll",
  "CAIXESBBXXX",
  "EUR",
  /^ES•• ···· 1332$/,
  /^[0-9a-f-]{36}$/,
  /^hace /,
  /^\d{1,2}.*202\d/,
  /^[A-Z]{1,2}$/,
  /^(about:blank|unhandled-exception|invalid-uuid|validation-failed)$/,
];

vi.mock("next-intl/server", () => import("../../../_intlServer"));
const params = vi.hoisted(() => ({ current: {} as Record<string, string> }));
vi.mock("next/navigation", () => ({
  useParams: () => params.current,
  useRouter: () => ({ push: vi.fn(), refresh: vi.fn(), back: vi.fn() }),
}));

const spies = vi.hoisted(() => ({
  search: vi.fn(),
  find: vi.fn(),
  deleteBank: vi.fn(),
  accounts: vi.fn(),
  account: vi.fn(),
  create: vi.fn(),
}));
vi.mock("@/context/shared/dependency-injection/infrastructure/Container", async () =>
  (await import("./_mocks")).containerMock({
    BackOfficeBankCrudRepository: {
      search: spies.search,
      find: spies.find,
      delete: spies.deleteBank,
    },
    BackOfficeFindBank: { run: spies.find },
    BackOfficeDeleteBank: { run: spies.deleteBank },
    BackOfficeSearchBankAccounts: { run: spies.accounts },
    BackOfficeFindBankAccount: { run: spies.account },
    BackOfficeCreateBank: { run: spies.create },
    BackOfficeCreateBankAccount: { run: spies.create },
    BackOfficeCountBanks: { run: async () => 1234 },
  }),
);
vi.mock("@/context/shared/notification/infrastructure/Toast", async () =>
  (await import("./_mocks")).toastNotifierMock(),
);
vi.mock("@/context/shared/access/application/useCan", async () =>
  (await import("./_mocks")).useCanMock(),
);
vi.mock("@/context/backoffice/bank/infrastructure/bankRealtime", async () =>
  (await import("./_mocks")).bankRealtimeMock(),
);
vi.mock("@/context/backoffice/bankaccount/infrastructure/bankAccountRealtime", async () =>
  (await import("../bank-accounts/_mocks")).bankAccountRealtimeMock(),
);

function renderInSpanish(page: ReactElement): void {
  renderWithIntl(page, Locale.ES);
}

function refusal(overrides: Record<string, unknown> = {}): HttpError {
  return new HttpError({
    type: "unhandled-exception",
    title: "Something went wrong.",
    status: 500,
    detail: "The bank could not be saved.",
    instance: "i",
    "correlation-id": "c",
    ...overrides,
  });
}

beforeEach(() => {
  vi.clearAllMocks();
  localStorage.clear();
  document.documentElement.lang = Locale.ES;
  params.current = { id: ACME.id, accountId: ACCOUNT_ID };
  spies.search.mockResolvedValue(searchPage([HELD_BANK, BETA]));
  spies.find.mockResolvedValue(HELD_BANK);
  spies.accounts.mockResolvedValue({
    accounts: [ACCOUNT],
    hasNext: true,
    hasPrev: false,
    count: null,
    links: { next: "/next", prev: null },
  });
  spies.account.mockResolvedValue(ACCOUNT);
});

afterEach(() => {
  document.documentElement.removeAttribute("lang");
});

describe("the banks surface in a Spanish document", () => {
  it("speaks Spanish on the list, its filters and its selection", async () => {
    renderInSpanish(<BanksListPage />);
    await screen.findByTestId(`banks-table__row-${ACME.id}`);

    expect(screen.getByRole("heading", { level: 1 })).toHaveTextContent("Bancos");
    expect(await screen.findByText("1.234 bancos en total")).toBeInTheDocument();
    expect(misdeclaredWords(DATA)).toEqual([]);

    fireEvent.change(screen.getByTestId("banks-filters__sort-by"), { target: { value: "" } });
    fireEvent.click(screen.getByTestId("banks-list__view-toggle-cards"));
    fireEvent.click(await screen.findByTestId(`banks-cards__select-${ACME.id}`));
    expect(languageOf(await screen.findByTestId("banks-list__bulk-delete"))).toBe("en");
    expect(misdeclaredWords(DATA)).toEqual([]);
  });

  it.each([
    ["first run", () => spies.search.mockResolvedValue(searchPage([]))],
    ["a failure", () => spies.search.mockRejectedValue(refusal())],
  ])("speaks Spanish on %s", async (_case, arrange) => {
    arrange();
    renderInSpanish(<BanksListPage />);

    await waitFor(() =>
      expect(screen.getByTestId("banks-list")).toHaveAttribute(
        "data-state",
        expect.stringMatching(/empty|error/),
      ),
    );
    expect(misdeclaredWords(DATA)).toEqual([]);
  });

  it.each([
    ["one", [BETA.id], "1 banco eliminado"],
    ["two", [ACME.id, BETA.id], "2 bancos eliminados"],
  ])("reports the deletion of %s in Spanish, with its own agreement", async (_case, ids, said) => {
    spies.search.mockResolvedValue(searchPage([ACME, BETA]));
    spies.find.mockImplementation(async (id: string) => (id === ACME.id ? ACME : BETA));
    spies.deleteBank.mockResolvedValue(undefined);
    renderInSpanish(<BanksListPage />);
    for (const id of ids) {
      fireEvent.click(await screen.findByLabelText(`Select row ${id}`));
    }
    fireEvent.click(await screen.findByTestId("banks-list__bulk-delete"));
    fireEvent.click(await screen.findByTestId("banks-list__bulk-delete-confirm"));
    await waitFor(() => expect(toastNotifier.success).toHaveBeenCalledWith(said));
  });

  it("refuses to delete a bank with accounts in Spanish, and leads to those accounts", async () => {
    renderInSpanish(<BanksListPage />);
    await screen.findByTestId(`banks-table__row-${ACME.id}`);
    fireEvent.click(await openRowDeleteItem("banks-table", ACME.id));

    const link = await screen.findByTestId("banks-detail__delete-guard-view-accounts");
    expect(link).toHaveTextContent("Ver cuentas");
    expect(link).toHaveAttribute("href", `/backoffice/banks/${ACME.id}/accounts`);
    expect(misdeclaredWords(DATA)).toEqual([]);
  });

  it("speaks Spanish on the names of the columns that can be shown", async () => {
    renderInSpanish(<BanksListPage />);
    await screen.findByTestId(`banks-table__row-${ACME.id}`);
    fireEvent.click(screen.getByTestId("banks-list__columns"));

    const pinned = await screen.findByRole("menuitemcheckbox", {
      name: /^Nombre\s*\(always shown\)$/,
    });
    expect(languageOf(pinned)).toBe("es");
    expect(languageOf(within(pinned).getByText(/always shown/))).toBe("en");
    expect(misdeclaredWords(DATA)).toEqual([]);
  });

  it("speaks Spanish on the sheet that shows one bank beside the list", async () => {
    renderInSpanish(<BanksListPage />);
    const row = await screen.findByTestId(`banks-table__row-${ACME.id}`);
    row.focus();
    fireEvent.keyDown(row, { key: "o" });

    expect(await screen.findByTestId("banks-list__peek")).toHaveTextContent("Abrir detalle");
    expect(misdeclaredWords(DATA)).toEqual([]);
  });

  it("counts in Spanish the banks a partial deletion left, one and several", async () => {
    const said = async (failing: readonly string[]): Promise<void> => {
      spies.search.mockResolvedValue(searchPage([ACME, BETA]));
      spies.find.mockImplementation(async (id: string) => (id === ACME.id ? ACME : BETA));
      spies.deleteBank.mockImplementation(async (id: string) => {
        if (failing.includes(id)) throw new Error("x is not a function");
      });
      const view = renderWithIntl(<BanksListPage />, Locale.ES);
      for (const id of [ACME.id, BETA.id]) {
        fireEvent.click(await screen.findByLabelText(`Select row ${id}`));
      }
      fireEvent.click(await screen.findByTestId("banks-list__bulk-delete"));
      fireEvent.click(await screen.findByTestId("banks-list__bulk-delete-confirm"));
      expect(await screen.findByTestId("banks-list__delete-error")).toHaveTextContent(
        "Error inesperado",
      );
      view.unmount();
    };
    await said([BETA.id]);
    expect(toastNotifier.error).toHaveBeenLastCalledWith(expect.any(String), {
      description: "No se ha podido eliminar 1 de 2. Consulta los detalles del error.",
    });
    await said([ACME.id, BETA.id]);
    expect(toastNotifier.error).toHaveBeenLastCalledWith(expect.any(String), {
      description: "No se han podido eliminar 2 de 2. Consulta los detalles del error.",
    });
  });

  it.each([
    ["the list", <BanksListPage key="list" />],
    ["the detail", <BankDetailPage key="detail" />],
    ["the edit page", <EditBankPage key="edit" />],
    ["the accounts of a bank", <BankAccountsOfBankPage key="accounts" />],
    ["the edit page of an account", <EditAccountOfBankPage key="account" />],
  ])(
    "tells a failure of the page itself in Spanish on %s, without its message",
    async (_, page) => {
      for (const spy of [spies.search, spies.find, spies.accounts, spies.account]) {
        spy.mockRejectedValue(new Error("x is not a function"));
      }
      renderInSpanish(page);
      expect(languageOf(await screen.findByText("Error inesperado"))).toBe("es");
      expect(screen.queryByText(/is not a function/)).not.toBeInTheDocument();
      expect(misdeclaredWords(DATA)).toEqual([]);
    },
  );

  it("speaks Spanish on the detail and leads to the edit form and the accounts", async () => {
    renderInSpanish(<BankDetailPage />);

    const edit = await screen.findByTestId("banks-detail__edit-button");
    expect(edit).toHaveTextContent("Editar");
    expect(edit).toHaveAttribute("href", `/backoffice/banks/${ACME.id}/edit`);
    expect(misdeclaredWords(DATA)).toEqual([]);
  });

  it("speaks Spanish on the edit page and its logo control", async () => {
    renderInSpanish(
      <WithSession session={BANK_WRITER}>
        <EditBankPage />
      </WithSession>,
    );
    expect(await screen.findByTestId("bank-form__submit")).toHaveTextContent("Guardar cambios");
    expect(misdeclaredWords(DATA)).toEqual([]);
  });

  it.each([
    ["a bank", "Nuevo banco", () => NewBankPage()],
    [
      "an account",
      "Nueva cuenta",
      () => NewAccountOfBankPage({ params: Promise.resolve({ id: ACME.id }) }),
    ],
  ])("speaks Spanish where %s is created", async (_case, heading, page) => {
    speak(Locale.ES);
    renderInSpanish(await page());
    speak(Locale.EN);
    expect(screen.getByRole("heading", { level: 1 })).toHaveTextContent(heading);
    expect(misdeclaredWords(DATA)).toEqual([]);
  });

  it("speaks Spanish when the bank is not found", async () => {
    spies.find.mockRejectedValue(refusal({ type: "bank-not-found", status: 404 }));
    renderInSpanish(<BankDetailPage />);
    expect(await screen.findByText("Banco no encontrado")).toBeInTheDocument();
    expect(misdeclaredWords(DATA)).toEqual([]);
  });
});

describe("the accounts of a bank in a Spanish document", () => {
  it("speaks Spanish on the list", async () => {
    renderInSpanish(<BankAccountsOfBankPage />);
    await screen.findByTestId(`bank-accounts-table__row-${ACCOUNT_ID}`);
    expect(screen.getByRole("heading", { level: 1 })).toHaveTextContent("Cuentas asociadas");
    expect(misdeclaredWords(DATA)).toEqual([]);
  });

  it("tells a malformed bank id in Spanish, as its own finding", async () => {
    params.current = { id: "nope" };
    renderInSpanish(<BankAccountsOfBankPage />);
    expect(languageOf(await screen.findByText("Referencia de banco no válida"))).toBe("es");
    expect(spies.accounts).not.toHaveBeenCalled();
    expect(misdeclaredWords(DATA)).toEqual([]);
  });

  it("speaks Spanish on the edit page and its status control", async () => {
    renderInSpanish(<EditAccountOfBankPage />);
    expect(await screen.findByTestId("bank-account-status__save")).toHaveTextContent(
      "Cambiar estado",
    );
    expect(screen.getByTestId("bank-account-status__select")).toHaveTextContent(
      "ActivaInactivaCerrada",
    );
    expect(misdeclaredWords(DATA)).toEqual([]);
  });
});

/** The first message a schema gives for a field, which is English whatever the reader speaks. */
function schemaMessage(
  schema: typeof BankSchema | typeof BankAccountSchema,
  values: Record<string, string>,
  field: string,
): string | undefined {
  const parsed = schema.safeParse(values);
  return parsed.error?.issues.find((issue) => issue.path[0] === field)?.message;
}

const BANK_VALUES = { name: "Acme Savings", shortName: "ACME" };
const ACCOUNT_VALUES = {
  holderName: "Alice Holder",
  iban: "ES9121000418450200051332",
  bic: "",
  alias: "",
  currency: "EUR",
};

const BANK_RULES = [
  ["name", "bank-form__name", "", "El nombre es obligatorio."],
  ["name", "bank-form__name", "x".repeat(256), /^El nombre no puede superar los 255 caracteres/],
  ["shortName", "bank-form__short-name", "", "El código es obligatorio."],
  ["shortName", "bank-form__short-name", "x".repeat(51), /^El código no puede superar los 50/],
] as const;

const ACCOUNT_RULES = [
  ["holderName", "holder-name", "", "El nombre del titular es obligatorio."],
  ["holderName", "holder-name", "x".repeat(256), /^El nombre del titular no puede superar los 255/],
  ["iban", "iban", "", "El IBAN es obligatorio."],
  ["iban", "iban", `ES91${"1".repeat(31)}`, "El IBAN no puede superar los 34 caracteres."],
  ["iban", "iban", "nope", "Introduce un IBAN válido."],
  ["bic", "bic", "CAIXESBBXXXX", "El BIC no puede superar los 11 caracteres."],
  ["bic", "bic", "CAIX", "Introduce un BIC válido."],
  ["alias", "alias", "x".repeat(101), "El alias no puede superar los 100 caracteres."],
] as const;

describe("each rule a form checks", () => {
  function fill(prefix: string, values: Record<string, string>): void {
    for (const [name, value] of Object.entries(values)) {
      fireEvent.change(screen.getByTestId(`${prefix}__${name}`), { target: { value } });
    }
    fireEvent.submit(screen.getByTestId(prefix));
  }

  it.each(BANK_RULES)(
    "words rule %# on the bank's %s as the schema does, and in Spanish",
    async (field, testId, value, spanish) => {
      const english = schemaMessage(BankSchema, { ...BANK_VALUES, [field]: value }, field);
      const typed = { name: "Acme Savings", "short-name": "ACME" };
      const form = <BankForm mode={PersistenceAction.CREATING} />;

      const first = renderWithIntl(form);
      fill("bank-form", { ...typed, [testId.replace("bank-form__", "")]: value });
      expect(english).toBeDefined();
      expect(await screen.findByText(english ?? "")).toBeInTheDocument();
      first.unmount();

      renderInSpanish(form);
      fill("bank-form", { ...typed, [testId.replace("bank-form__", "")]: value });
      expect(languageOf(await screen.findByText(spanish))).toBe("es");
    },
  );

  it.each(ACCOUNT_RULES)(
    "words rule %# on the account's %s as the schema does, and in Spanish",
    async (field, testId, value, spanish) => {
      const english = schemaMessage(
        BankAccountSchema,
        { ...ACCOUNT_VALUES, [field]: value },
        field,
      );
      const typed = { "holder-name": "Alice Holder", iban: ACCOUNT_VALUES.iban };
      const form = <BankAccountForm mode={PersistenceAction.CREATING} bankId={ACME.id} />;

      const first = renderWithIntl(form);
      fill("bank-account-form", { ...typed, [testId]: value });
      expect(english).toBeDefined();
      expect(await screen.findByText(english ?? "")).toBeInTheDocument();
      first.unmount();

      renderInSpanish(form);
      fill("bank-account-form", { ...typed, [testId]: value });
      expect(languageOf(await screen.findByText(spanish))).toBe("es");
    },
  );

  it("shows a violation the server sent as it was sent, declared English", async () => {
    const sent = "This IBAN is already in use.";
    spies.create.mockRejectedValue(
      refusal({ status: 422, violations: [{ field: "iban", message: sent }] }),
    );
    renderInSpanish(<BankAccountForm mode={PersistenceAction.CREATING} bankId={ACME.id} />);
    fill("bank-account-form", { "holder-name": "Alice Holder", iban: ACCOUNT_VALUES.iban });

    expect(languageOf(await screen.findByText(sent))).toBe("en");
    expect(misdeclaredWords(DATA)).toEqual([]);
  });

  it("shows a violation the server worded in Spanish as it was sent, declared Spanish", async () => {
    const sent = "Ya existe una cuenta bancaria con ese IBAN.";
    spies.create.mockRejectedValue(
      answeredInSpanish(refusal({ status: 422, violations: [{ field: "iban", message: sent }] })),
    );
    renderInSpanish(<BankAccountForm mode={PersistenceAction.CREATING} bankId={ACME.id} />);
    fill("bank-account-form", { "holder-name": "Alice Holder", iban: ACCOUNT_VALUES.iban });

    expect(languageOf(await screen.findByText(sent))).toBe("es");
    expect(misdeclaredWords([...DATA, sent])).toEqual([]);
  });

  it("shows a failure the server worded in Spanish as it was sent, declared Spanish", async () => {
    spies.create.mockRejectedValue(answeredInSpanish(refusal({ title: "Algo ha fallado." })));
    renderInSpanish(<BankForm mode={PersistenceAction.CREATING} />);
    fill("bank-form", { name: "Acme Savings", "short-name": "ACME" });

    const title = await screen.findByText("Algo ha fallado.");
    expect(title).toHaveAttribute("lang", "es");
  });

  it("shows a failure the server worded in English as it was sent, declared English", async () => {
    spies.create.mockRejectedValue(refusal());
    renderInSpanish(<BankForm mode={PersistenceAction.CREATING} />);
    fill("bank-form", { name: "Acme Savings", "short-name": "ACME" });

    expect(languageOf(await screen.findByText("Something went wrong."))).toBe("en");
    expect(misdeclaredWords(DATA)).toEqual([]);
  });
});
