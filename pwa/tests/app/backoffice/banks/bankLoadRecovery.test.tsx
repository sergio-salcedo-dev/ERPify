import { beforeEach, describe, expect, it, vi } from "vitest";
import { act, fireEvent, screen, waitFor } from "@testing-library/react";
import { renderWithIntl } from "../../../_intl";
import BankDetailPage from "@/app/backoffice/banks/[id]/page";
import EditBankPage from "@/app/backoffice/banks/[id]/edit/page";
import { Bank } from "@/context/backoffice/bank/domain/Bank";
import type { BankRealtimeHandlers } from "@/context/backoffice/bank/infrastructure/bankRealtime";
import type { ProblemDetails } from "@/context/shared/error/domain/ProblemDetails";
import { HttpError } from "@/context/shared/http-client/domain/HttpError";
import { toastNotifier } from "@/context/shared/notification/infrastructure/Toast";
import { ACME as BANK } from "./_fixtures";
import { BANK_READER, WithSession } from "./_session";

/** A read of one bank that fails, arrives late or finds the bank gone. */

const OTHER = Bank.fromPrimitives({
  ...BANK,
  id: "22222222-2222-4222-8222-222222222222",
  name: "Other Bank",
});

const route = vi.hoisted(() => ({ id: "" }));
const push = vi.hoisted(() => vi.fn());
vi.mock("next/navigation", async () => ({
  ...(await import("./_mocks")).routerMock({ push }),
  useParams: () => ({ id: route.id }),
}));

vi.mock("@/context/shared/access/application/useCan", async () =>
  (await import("./_mocks")).useCanMock(),
);

const findRun = vi.hoisted(() => vi.fn());
const deleteRun = vi.hoisted(() => vi.fn());
vi.mock("@/context/shared/dependency-injection/infrastructure/Container", async () =>
  (await import("./_mocks")).containerMock({
    BackOfficeFindBank: { run: findRun },
    BackOfficeDeleteBank: { run: deleteRun },
    BackOfficeUpdateBank: { run: vi.fn() },
    ImageUploader: { upload: vi.fn(), remove: vi.fn() },
  }),
);

vi.mock("@/context/shared/notification/infrastructure/Toast", async () =>
  (await import("./_mocks")).toastNotifierMock(),
);

const realtime = vi.hoisted(() => ({ handlers: null as BankRealtimeHandlers | null }));
vi.mock("@/context/backoffice/bank/infrastructure/bankRealtime", async () =>
  (await import("./_mocks")).bankRealtimeMock((handlers) => {
    realtime.handlers = handlers;
  }),
);

function failure(
  status: number,
  type = status === 404 ? "bank-not-found" : "unhandled-exception",
): HttpError {
  const problem: ProblemDetails = {
    type,
    title: status === 404 ? "Bank not found" : "Something went wrong.",
    status,
    instance: "01926e7e-7b8a-7c4e-9f31-000000000500",
    "correlation-id": "01926e7e-7b8a-7c4e-9f30-000000000500",
  };
  return new HttpError(problem);
}

beforeEach(() => {
  vi.clearAllMocks();
  findRun.mockReset();
  realtime.handlers = null;
  route.id = BANK.id;
});

describe("Bank detail — a read that did not answer with the bank", () => {
  it("offers a retry that loads the bank and keeps the focus on the page", async () => {
    findRun.mockRejectedValueOnce(failure(500)).mockResolvedValueOnce(BANK);
    renderWithIntl(<BankDetailPage />);

    fireEvent.click(await screen.findByTestId("banks-detail__retry"));

    expect(screen.getByTestId("banks-detail__loading")).toBeInTheDocument();
    expect(await screen.findByTestId("banks-detail__name")).toHaveTextContent(BANK.name);
    expect(screen.getByTestId("banks-detail")).toHaveFocus();
  });

  it("shows that the bank is gone when a reconnect finds it deleted", async () => {
    findRun.mockResolvedValueOnce(BANK).mockRejectedValueOnce(failure(404));
    renderWithIntl(<BankDetailPage />);
    await screen.findByTestId("banks-detail__name");

    act(() => realtime.handlers?.onReconnect?.());

    expect(await screen.findByTestId("banks-detail__not-found")).toBeInTheDocument();
    expect(screen.queryByTestId("banks-detail__name")).toBeNull();
  });

  it("keeps the bank on screen when a reconnect fails for another reason", async () => {
    findRun.mockResolvedValueOnce(BANK).mockRejectedValueOnce(failure(500));
    renderWithIntl(<BankDetailPage />);
    await screen.findByTestId("banks-detail__name");

    await act(async () => realtime.handlers?.onReconnect?.());

    expect(findRun).toHaveBeenCalledTimes(2);
    expect(screen.getByTestId("banks-detail__name")).toBeInTheDocument();
  });

  it("keeps the record when a reconnect gets a 404 that is not the API's own", async () => {
    findRun.mockResolvedValueOnce(BANK).mockRejectedValueOnce(failure(404, "unhandled-exception"));
    renderWithIntl(<BankDetailPage />);
    await screen.findByTestId("banks-detail__name");

    await act(async () => realtime.handlers?.onReconnect?.());

    expect(findRun).toHaveBeenCalledTimes(2);
    expect(screen.getByTestId("banks-detail__name")).toBeInTheDocument();
  });

  it("moves the focus to the page when the record under it is gone", async () => {
    findRun.mockResolvedValueOnce(BANK).mockRejectedValueOnce(failure(404));
    renderWithIntl(<BankDetailPage />);
    (await screen.findByTestId("banks-detail__edit-button")).focus();

    act(() => realtime.handlers?.onReconnect?.());

    await screen.findByTestId("banks-detail__not-found");
    expect(screen.getByTestId("banks-detail")).toHaveFocus();
  });

  it("moves the focus to the page when the delete dialog goes with the record", async () => {
    findRun.mockResolvedValueOnce(BANK).mockRejectedValueOnce(failure(404));
    renderWithIntl(<BankDetailPage />);
    fireEvent.click(await screen.findByTestId("banks-detail__delete-button"));
    const dialog = await screen.findByTestId("banks-detail__delete-dialog");
    await waitFor(() => expect(dialog).toContainElement(document.activeElement as HTMLElement));

    act(() => realtime.handlers?.onReconnect?.());

    await screen.findByTestId("banks-detail__not-found");
    await waitFor(() => expect(screen.getByTestId("banks-detail")).toHaveFocus());
  });

  it("keeps what a reconnect read when the retry before it fails late", async () => {
    let failLate: (reason: unknown) => void = () => {};
    findRun
      .mockRejectedValueOnce(failure(500))
      .mockImplementationOnce(() => new Promise((_resolve, reject) => (failLate = reject)))
      .mockResolvedValueOnce(BANK);
    renderWithIntl(<BankDetailPage />);
    fireEvent.click(await screen.findByTestId("banks-detail__retry"));

    act(() => realtime.handlers?.onReconnect?.());
    await screen.findByTestId("banks-detail__name");
    await act(async () => failLate(failure(500)));

    expect(screen.getByTestId("banks-detail__name")).toBeInTheDocument();
  });

  it("shows the failure of a reconnect read that took the place of the first load", async () => {
    findRun
      .mockImplementationOnce(() => new Promise(() => undefined))
      .mockRejectedValueOnce(failure(500));
    renderWithIntl(<BankDetailPage />);

    act(() => realtime.handlers?.onReconnect?.());

    expect(await screen.findByTestId("banks-detail__retry")).toBeInTheDocument();
  });

  it("drops the late answer of the bank the reader has left", async () => {
    let answerLate: (bank: Bank) => void = () => {};
    findRun
      .mockResolvedValueOnce(BANK)
      .mockImplementationOnce(() => new Promise<Bank>((resolve) => (answerLate = resolve)))
      .mockResolvedValueOnce(OTHER);
    const { rerender } = renderWithIntl(<BankDetailPage />);
    await screen.findByTestId("banks-detail__name");
    act(() => realtime.handlers?.onReconnect?.());

    route.id = OTHER.id;
    rerender(<BankDetailPage />);
    await waitFor(() =>
      expect(screen.getByTestId("banks-detail__name")).toHaveTextContent(OTHER.name),
    );
    await act(async () => answerLate(BANK));

    expect(screen.getByTestId("banks-detail__name")).toHaveTextContent(OTHER.name);
  });

  it("says the bank is no longer available when someone else deletes it", async () => {
    findRun.mockResolvedValue(BANK);
    renderWithIntl(<BankDetailPage />);
    await screen.findByTestId("banks-detail__name");

    act(() => realtime.handlers?.onDeleted?.(BANK.id));

    expect(push).toHaveBeenCalledWith("/backoffice/banks");
    expect(toastNotifier.success).not.toHaveBeenCalled();
    expect(toastNotifier.info).toHaveBeenCalledWith("Bank deleted", {
      description: "Acme Savings was removed and is no longer available.",
    });
  });
});

describe("Bank detail — one deletion, told once", () => {
  async function confirmDelete(): Promise<void> {
    fireEvent.click(await screen.findByTestId("banks-detail__delete-button"));
    fireEvent.click(await screen.findByTestId("banks-detail__delete-confirm"));
  }

  it.each(["before", "after"])(
    "says it once when the event arrives %s the answer",
    async (when) => {
      let answer: () => void = () => {};
      findRun.mockResolvedValue(BANK);
      deleteRun.mockImplementation(() => new Promise<void>((resolve) => (answer = resolve)));
      renderWithIntl(<BankDetailPage />);
      await confirmDelete();
      const event = () => act(() => realtime.handlers?.onDeleted?.(BANK.id));

      if (when === "before") event();
      await act(async () => answer());
      if (when === "after") event();

      const told =
        vi.mocked(toastNotifier.success).mock.calls.length +
        vi.mocked(toastNotifier.info).mock.calls.length;
      expect(told).toBe(1);
      expect(push).toHaveBeenCalledTimes(1);
    },
  );

  it("does not report a failed delete of a bank someone else has already deleted", async () => {
    let fail: (reason: unknown) => void = () => {};
    findRun.mockResolvedValue(BANK);
    deleteRun.mockImplementation(() => new Promise((_resolve, reject) => (fail = reject)));
    renderWithIntl(<BankDetailPage />);
    await confirmDelete();

    act(() => realtime.handlers?.onDeleted?.(BANK.id));
    await act(async () => fail(failure(404)));

    expect(toastNotifier.info).toHaveBeenCalledTimes(1);
    expect(toastNotifier.error).not.toHaveBeenCalled();
  });
});

describe("Bank edit — a failed read", () => {
  it("offers a retry that loads the form and keeps the focus on the page", async () => {
    findRun.mockRejectedValueOnce(failure(500)).mockResolvedValueOnce(BANK);
    renderWithIntl(
      <WithSession session={BANK_READER}>
        <EditBankPage />
      </WithSession>,
    );

    fireEvent.click(await screen.findByTestId("banks-edit__retry"));

    expect(screen.getByTestId("banks-edit__loading")).toBeInTheDocument();
    expect(await screen.findByTestId("bank-form")).toBeInTheDocument();
    expect(screen.getByTestId("banks-edit")).toHaveFocus();
  });
});
