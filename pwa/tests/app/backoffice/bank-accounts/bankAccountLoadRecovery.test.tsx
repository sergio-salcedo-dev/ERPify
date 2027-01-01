import { beforeEach, describe, expect, it, vi } from "vitest";
import { act, fireEvent, screen, waitFor } from "@testing-library/react";
import { renderWithIntl } from "../../../_intl";
import BankAccountDetailPage from "@/app/backoffice/bank-accounts/[id]/page";
import StandaloneEditBankAccountPage from "@/app/backoffice/bank-accounts/[id]/edit/page";
import EditBankAccountPage from "@/app/backoffice/banks/[id]/accounts/[accountId]/edit/page";
import { BankAccount } from "@/context/backoffice/bankaccount/domain/BankAccount";
import type { BankAccountRealtimeHandlers } from "@/context/backoffice/bankaccount/infrastructure/bankAccountRealtime";
import { HttpError } from "@/context/shared/http-client/domain/HttpError";
import { toastNotifier } from "@/context/shared/notification/infrastructure/Toast";

/** A read of one account that fails, or finds the account gone. */

const ACCOUNT_ID = vi.hoisted(() => "aaaaaaaa-aaaa-4aaa-8aaa-000000000001");
const BANK_ID = "11111111-1111-4111-8111-111111111111";

const ACCOUNT = BankAccount.fromPrimitives({
  id: ACCOUNT_ID,
  holderName: "Alice Holder",
  iban: "ES9121000418450200051332",
  bic: null,
  alias: null,
  currency: "EUR",
  status: "ACTIVE",
  bankId: BANK_ID,
  createdAt: "2026-01-01T10:00:00Z",
  updatedAt: "2026-02-01T10:00:00Z",
});
const CLOSED = BankAccount.fromPrimitives({ ...ACCOUNT, status: "CLOSED" });

const params = vi.hoisted(() => ({ current: {} as Record<string, string> }));
const push = vi.hoisted(() => vi.fn());
vi.mock("next/navigation", async () => ({
  ...(await import("./_mocks")).routerMock({ push }, {}),
  useParams: () => params.current,
}));

const run = vi.hoisted(() => vi.fn());
const deleteRun = vi.hoisted(() => vi.fn());
vi.mock("@/context/shared/dependency-injection/infrastructure/Container", async () =>
  (await import("./_mocks")).containerMock({
    BackOfficeFindBankAccount: { run },
    BackOfficeDeleteBankAccount: { run: deleteRun },
  }),
);

vi.mock("@/context/shared/notification/infrastructure/Toast", async () =>
  (await import("./_mocks")).toastNotifierMock(),
);

vi.mock("@/context/shared/access/application/useCan", async () =>
  (await import("./_mocks")).useCanMock(),
);

const realtime = vi.hoisted(() => ({
  handlers: undefined as BankAccountRealtimeHandlers | undefined,
}));
vi.mock("@/context/backoffice/bankaccount/infrastructure/bankAccountRealtime", async () =>
  (await import("./_mocks")).bankAccountRealtimeMock((handlers) => {
    realtime.handlers = handlers;
  }),
);

function failure(
  status: number,
  type = status === 404 ? "bank-account-not-found" : "unhandled-exception",
): HttpError {
  return new HttpError({
    type,
    title: status === 404 ? "Account not found" : "Something went wrong.",
    status,
    instance: "01926e7e-7b8a-7c4e-9f31-000000000500",
    "correlation-id": "01926e7e-7b8a-7c4e-9f30-000000000500",
  });
}

beforeEach(() => {
  vi.clearAllMocks();
  run.mockReset();
  realtime.handlers = undefined;
  params.current = { id: ACCOUNT_ID };
});

describe("Bank account — a failed read offers a retry", () => {
  it("loads the detail and keeps the focus on the page", async () => {
    run.mockRejectedValueOnce(failure(500)).mockResolvedValueOnce(ACCOUNT);
    renderWithIntl(<BankAccountDetailPage />);

    fireEvent.click(await screen.findByTestId("bank-accounts-detail__retry"));

    expect(screen.getByTestId("bank-accounts-detail__loading")).toBeInTheDocument();
    expect(await screen.findByTestId("bank-accounts-detail__holder")).toBeInTheDocument();
    expect(screen.getByTestId("bank-accounts-detail")).toHaveFocus();
  });

  it("loads the standalone edit form", async () => {
    run.mockRejectedValueOnce(failure(500)).mockResolvedValueOnce(ACCOUNT);
    renderWithIntl(<StandaloneEditBankAccountPage />);

    fireEvent.click(await screen.findByTestId("bank-account-edit__retry"));

    expect(screen.getByTestId("bank-account-edit__loading")).toBeInTheDocument();
    expect(await screen.findByTestId("bank-account-form")).toBeInTheDocument();
    expect(screen.getByTestId("bank-account-edit")).toHaveFocus();
  });

  it("loads the edit form reached through a bank", async () => {
    params.current = { id: BANK_ID, accountId: ACCOUNT_ID };
    run.mockRejectedValueOnce(failure(500)).mockResolvedValueOnce(ACCOUNT);
    renderWithIntl(<EditBankAccountPage />);

    fireEvent.click(await screen.findByTestId("bank-accounts-edit__retry"));

    expect(await screen.findByTestId("bank-account-form")).toBeInTheDocument();
    expect(screen.getByTestId("bank-accounts-edit")).toHaveFocus();
  });
});

describe("Bank account detail — its actions", () => {
  it("names the account in Delete as in Edit", async () => {
    run.mockResolvedValueOnce(ACCOUNT);
    renderWithIntl(<BankAccountDetailPage />);

    expect(await screen.findByTestId("bank-accounts-detail__edit-button")).toHaveAccessibleName(
      "Edit account Alice Holder",
    );
    expect(screen.getByTestId("bank-accounts-detail__delete-button")).toHaveAccessibleName(
      "Delete account Alice Holder",
    );
  });
});

describe("Bank account detail — a reconcile that finds the account gone", () => {
  it("shows that the account is gone", async () => {
    run.mockResolvedValueOnce(ACCOUNT).mockRejectedValueOnce(failure(404));
    renderWithIntl(<BankAccountDetailPage />);
    await screen.findByTestId("bank-accounts-detail__holder");

    act(() => realtime.handlers?.onReconnect?.());

    expect(await screen.findByTestId("bank-accounts-detail__not-found")).toBeInTheDocument();
  });

  it("keeps the account on screen when the reconcile fails for another reason", async () => {
    run.mockResolvedValueOnce(ACCOUNT).mockRejectedValueOnce(failure(500));
    renderWithIntl(<BankAccountDetailPage />);
    await screen.findByTestId("bank-accounts-detail__holder");

    await act(async () => realtime.handlers?.onReconnect?.());

    expect(run).toHaveBeenCalledTimes(2);
    expect(screen.getByTestId("bank-accounts-detail__holder")).toBeInTheDocument();
  });

  it("keeps the record when a reconnect gets a 404 that is not the API's own", async () => {
    run.mockResolvedValueOnce(ACCOUNT).mockRejectedValueOnce(failure(404, "unhandled-exception"));
    renderWithIntl(<BankAccountDetailPage />);
    await screen.findByTestId("bank-accounts-detail__holder");

    await act(async () => realtime.handlers?.onReconnect?.());

    expect(run).toHaveBeenCalledTimes(2);
    expect(screen.getByTestId("bank-accounts-detail__holder")).toBeInTheDocument();
  });

  it("moves the focus to the page when the record under it is gone", async () => {
    run.mockResolvedValueOnce(ACCOUNT).mockRejectedValueOnce(failure(404));
    renderWithIntl(<BankAccountDetailPage />);
    (await screen.findByTestId("bank-accounts-detail__edit-button")).focus();

    act(() => realtime.handlers?.onReconnect?.());

    await screen.findByTestId("bank-accounts-detail__not-found");
    expect(screen.getByTestId("bank-accounts-detail")).toHaveFocus();
  });

  it("moves the focus to the page when the delete dialog goes with the record", async () => {
    run.mockResolvedValueOnce(ACCOUNT).mockRejectedValueOnce(failure(404));
    renderWithIntl(<BankAccountDetailPage />);
    fireEvent.click(await screen.findByTestId("bank-accounts-detail__delete-button"));
    const dialog = await screen.findByTestId("bank-accounts-detail__delete-dialog");
    await waitFor(() => expect(dialog).toContainElement(document.activeElement as HTMLElement));

    act(() => realtime.handlers?.onReconnect?.());

    await screen.findByTestId("bank-accounts-detail__not-found");
    await waitFor(() => expect(screen.getByTestId("bank-accounts-detail")).toHaveFocus());
  });

  it("keeps what a reconnect read when the retry before it fails late", async () => {
    let failLate: (reason: unknown) => void = () => {};
    run
      .mockRejectedValueOnce(failure(500))
      .mockImplementationOnce(() => new Promise((_resolve, reject) => (failLate = reject)))
      .mockResolvedValueOnce(ACCOUNT);
    renderWithIntl(<BankAccountDetailPage />);
    fireEvent.click(await screen.findByTestId("bank-accounts-detail__retry"));

    act(() => realtime.handlers?.onReconnect?.());
    await screen.findByTestId("bank-accounts-detail__holder");
    await act(async () => failLate(failure(500)));

    expect(screen.getByTestId("bank-accounts-detail__holder")).toBeInTheDocument();
  });

  it("shows the failure of a reconnect read that took the place of the first load", async () => {
    run
      .mockImplementationOnce(() => new Promise(() => undefined))
      .mockRejectedValueOnce(failure(500));
    renderWithIntl(<BankAccountDetailPage />);

    act(() => realtime.handlers?.onReconnect?.());

    expect(await screen.findByTestId("bank-accounts-detail__retry")).toBeInTheDocument();
  });
});

describe("Bank account detail — one deletion, told once", () => {
  it("names the account another person deleted, and says it once", async () => {
    run.mockResolvedValue(ACCOUNT);
    renderWithIntl(<BankAccountDetailPage />);
    await screen.findByTestId("bank-accounts-detail__holder");
    const deleted = { kind: "deleted", id: ACCOUNT_ID, bankId: BANK_ID } as const;

    act(() => {
      realtime.handlers?.onDeleted?.(deleted);
      realtime.handlers?.onDeleted?.(deleted);
    });

    expect(toastNotifier.info).toHaveBeenCalledTimes(1);
    expect(toastNotifier.info).toHaveBeenCalledWith("Account deleted", {
      description: "Alice Holder was removed and is no longer available.",
    });
    expect(push).toHaveBeenCalledTimes(1);
  });

  it("says the reader's own delete once, whichever of the event and the answer comes first", async () => {
    let answer: () => void = () => {};
    run.mockResolvedValue(CLOSED);
    deleteRun.mockImplementation(() => new Promise<void>((resolve) => (answer = resolve)));
    renderWithIntl(<BankAccountDetailPage />);
    fireEvent.click(await screen.findByTestId("bank-accounts-detail__delete-button"));
    fireEvent.click(await screen.findByTestId("bank-accounts-detail__delete-confirm"));

    act(() => realtime.handlers?.onDeleted?.({ kind: "deleted", id: ACCOUNT_ID, bankId: BANK_ID }));
    await act(async () => answer());

    expect(toastNotifier.info).toHaveBeenCalledTimes(1);
    expect(toastNotifier.success).not.toHaveBeenCalled();
    expect(push).toHaveBeenCalledTimes(1);
  });
});
