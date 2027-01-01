import { hasUnsavedWork } from "@/context/shared/navigation/application/unsavedWork";
import { beforeEach, describe, expect, it, vi } from "vitest";
import { useState } from "react";
import { act, fireEvent, screen, waitFor, within } from "@testing-library/react";
import { renderWithIntl } from "../../../../_intl";
import { BankAccountStatusControl } from "@/app/backoffice/banks/[id]/accounts/_components/BankAccountStatusControl";
import {
  BankAccount,
  type BankAccountStatus,
} from "@/context/backoffice/bankaccount/domain/BankAccount";
import { REQUEST_TIMEOUT } from "@/context/shared/http-client/domain/HttpClient";
import { HttpError } from "@/context/shared/http-client/domain/HttpError";
import type { ProblemDetails } from "@/context/shared/error/domain/ProblemDetails";

const changeRun = vi.hoisted(() => vi.fn());

vi.mock("@/context/shared/dependency-injection/infrastructure/Container", () => ({
  container: {
    get: (token: string) => {
      if (token === "BackOfficeChangeBankAccountStatus") return { run: changeRun };
      throw new Error(`Unexpected DI token ${token}`);
    },
  },
}));

vi.mock("@/context/shared/notification/infrastructure/Toast", () => ({
  toastNotifier: {
    success: vi.fn(),
    error: vi.fn(),
    info: vi.fn(),
    warning: vi.fn(),
    dismissAll: vi.fn(),
  },
}));

function account(status: BankAccountStatus = "ACTIVE"): BankAccount {
  return BankAccount.fromPrimitives({
    id: "0190ffff-aaaa-7bbb-8ccc-0d1e2f3a4b5c",
    bankId: "11111111-1111-7111-8111-111111111111",
    holderName: "Acme Corp",
    iban: "ES9121000418450200051332",
    bic: null,
    alias: null,
    currency: "EUR",
    status,
    createdAt: "2026-01-01T00:00:00+00:00",
    updatedAt: "2026-01-02T00:00:00+00:00",
  });
}

function problem(overrides: Partial<ProblemDetails> = {}): ProblemDetails {
  return {
    type: "unhandled-exception",
    title: "Something went wrong.",
    status: 500,
    instance: "01H-instance",
    "correlation-id": "01H-correlation",
    ...overrides,
  };
}

describe("BankAccountStatusControl", () => {
  beforeEach(() => {
    vi.clearAllMocks();
  });

  it("save is disabled until the status changes, then PATCHes and hands the account back", async () => {
    const onChanged = vi.fn();
    changeRun.mockResolvedValueOnce(account("CLOSED"));
    renderWithIntl(<BankAccountStatusControl account={account("ACTIVE")} onChanged={onChanged} />);

    const save = screen.getByTestId("bank-account-status__save");
    expect(save).toBeDisabled();
    expect(hasUnsavedWork()).toBe(false);

    fireEvent.change(screen.getByTestId("bank-account-status__select"), {
      target: { value: "CLOSED" },
    });
    expect(save).toBeEnabled();
    expect(hasUnsavedWork()).toBe(true);
    fireEvent.click(save);

    await waitFor(() =>
      expect(changeRun).toHaveBeenCalledWith("0190ffff-aaaa-7bbb-8ccc-0d1e2f3a4b5c", "CLOSED"),
    );
    expect(onChanged).toHaveBeenCalledWith(expect.objectContaining({ status: "CLOSED" }));
  });

  it("gives the focus to the list of statuses once the button it was on has nothing left to save", async () => {
    let settle: (updated: BankAccount) => void = () => {};
    changeRun.mockReturnValueOnce(
      new Promise((resolve) => {
        settle = resolve;
      }),
    );
    function Page() {
      const [current, setCurrent] = useState(account("ACTIVE"));
      return <BankAccountStatusControl account={current} onChanged={setCurrent} />;
    }
    renderWithIntl(<Page />);
    const select = screen.getByTestId("bank-account-status__select");
    fireEvent.change(select, { target: { value: "CLOSED" } });
    const save = screen.getByTestId("bank-account-status__save");
    save.focus();
    fireEvent.click(save);
    expect(select).toBeDisabled();

    const focus = vi.spyOn(select, "focus");
    settle(account("CLOSED"));

    await waitFor(() => expect(select).toHaveFocus());
    // The notice and the message above it may have moved the page: the focus does not move it again.
    expect(focus).toHaveBeenCalledWith({ preventScroll: true });
    expect(save).toBeDisabled();
  });

  it("leaves the focus where the reader went while the status was being saved", async () => {
    let settle: (updated: BankAccount) => void = () => {};
    changeRun.mockReturnValueOnce(
      new Promise((resolve) => {
        settle = resolve;
      }),
    );
    renderWithIntl(
      <>
        <input aria-label="elsewhere" />
        <BankAccountStatusControl account={account("ACTIVE")} onChanged={vi.fn()} />
      </>,
    );
    fireEvent.change(screen.getByTestId("bank-account-status__select"), {
      target: { value: "CLOSED" },
    });
    const save = screen.getByTestId("bank-account-status__save");
    save.focus();
    fireEvent.click(save);
    screen.getByLabelText("elsewhere").focus();

    settle(account("CLOSED"));

    await waitFor(() => expect(screen.getByTestId("bank-account-status__select")).toBeEnabled());
    expect(screen.getByLabelText("elsewhere")).toHaveFocus();
  });

  it("sends one change when the button is pressed twice in the same instant", () => {
    changeRun.mockReturnValue(new Promise(() => {}));
    renderWithIntl(<BankAccountStatusControl account={account("ACTIVE")} onChanged={vi.fn()} />);
    fireEvent.change(screen.getByTestId("bank-account-status__select"), {
      target: { value: "CLOSED" },
    });
    const save = screen.getByTestId("bank-account-status__save");

    act(() => {
      save.click();
      save.click();
    });

    expect(changeRun).toHaveBeenCalledTimes(1);
  });

  it("does not claim the change failed when no answer arrived", async () => {
    changeRun.mockRejectedValueOnce(new HttpError(problem({ status: 0, type: REQUEST_TIMEOUT })));
    renderWithIntl(<BankAccountStatusControl account={account("ACTIVE")} onChanged={vi.fn()} />);
    fireEvent.change(screen.getByTestId("bank-account-status__select"), {
      target: { value: "INACTIVE" },
    });
    fireEvent.click(screen.getByTestId("bank-account-status__save"));

    expect(await screen.findByTestId("bank-account-status__error")).toHaveTextContent(
      "It is not known whether the status was changed",
    );
  });

  it("does not call the status unsaved while it is being saved", () => {
    changeRun.mockReturnValue(new Promise(() => {}));
    renderWithIntl(<BankAccountStatusControl account={account("ACTIVE")} onChanged={vi.fn()} />);
    const select = screen.getByTestId("bank-account-status__select");
    fireEvent.change(select, { target: { value: "INACTIVE" } });
    fireEvent.click(screen.getByTestId("bank-account-status__save"));

    expect(screen.queryByTestId("bank-account-status__unsaved")).toBeNull();
    expect(select).not.toHaveAttribute("aria-describedby");
  });

  it("while the outcome is unknown, does not call it unsaved and lets any status be sent", async () => {
    const onChanged = vi.fn();
    changeRun.mockRejectedValueOnce(new HttpError(problem({ status: 0, type: REQUEST_TIMEOUT })));
    renderWithIntl(<BankAccountStatusControl account={account("ACTIVE")} onChanged={onChanged} />);
    const select = screen.getByTestId("bank-account-status__select");
    const save = screen.getByTestId("bank-account-status__save");
    fireEvent.change(select, { target: { value: "INACTIVE" } });
    fireEvent.click(save);
    await screen.findByTestId("bank-account-status__error");

    expect(screen.queryByTestId("bank-account-status__unsaved")).toBeNull();
    expect(select).not.toHaveAttribute("aria-describedby");

    // The change may have been made, so going back to the first status is a change to send too.
    fireEvent.change(select, { target: { value: "ACTIVE" } });
    expect(save).toBeEnabled();
    changeRun.mockResolvedValueOnce(account("ACTIVE"));
    fireEvent.click(save);

    await waitFor(() => expect(onChanged).toHaveBeenCalled());
    expect(changeRun).toHaveBeenLastCalledWith("0190ffff-aaaa-7bbb-8ccc-0d1e2f3a4b5c", "ACTIVE");
    await waitFor(() => expect(save).toBeDisabled());
  });

  it("says that a chosen status is not saved with the rest of the form", () => {
    renderWithIntl(<BankAccountStatusControl account={account("ACTIVE")} onChanged={vi.fn()} />);
    const select = screen.getByTestId("bank-account-status__select");
    expect(select).not.toHaveAccessibleDescription();

    fireEvent.change(select, { target: { value: "INACTIVE" } });

    expect(select).toHaveAccessibleDescription(
      "Not saved yet. Use “Change status”: saving the details above does not save it.",
    );
  });

  it("re-syncs the dropdown when the account prop arrives with a different status", () => {
    const onChanged = vi.fn();
    const { rerender } = renderWithIntl(
      <BankAccountStatusControl account={account("ACTIVE")} onChanged={onChanged} />,
    );

    const select = screen.getByTestId<HTMLSelectElement>("bank-account-status__select");
    expect(select.value).toBe("ACTIVE");
    expect(
      within(screen.getByTestId("bank-account-status")).getByTestId("bank-account-status__save"),
    ).toBeDisabled();

    rerender(<BankAccountStatusControl account={account("INACTIVE")} onChanged={onChanged} />);

    expect(select.value).toBe("INACTIVE");
    expect(screen.getByTestId("bank-account-status__save")).toBeDisabled();
  });

  it("lets an authoritative status from another source override an unsaved selection", () => {
    const onChanged = vi.fn();
    const { rerender } = renderWithIntl(
      <BankAccountStatusControl account={account("ACTIVE")} onChanged={onChanged} />,
    );

    const select = screen.getByTestId<HTMLSelectElement>("bank-account-status__select");
    const save = screen.getByTestId("bank-account-status__save");

    fireEvent.change(select, { target: { value: "CLOSED" } });
    expect(select.value).toBe("CLOSED");
    expect(save).toBeEnabled();

    // A refetch/realtime update replaces the account with a different status: the
    // re-seed wins over the user's pending pick, so the dropdown tracks the
    // authoritative value and isDirty clears (no stale value can be saved).
    rerender(<BankAccountStatusControl account={account("INACTIVE")} onChanged={onChanged} />);

    expect(select.value).toBe("INACTIVE");
    expect(save).toBeDisabled();
    expect(onChanged).not.toHaveBeenCalled();
  });

  it("surfaces a server problem in the persistent error surface and does not report success", async () => {
    const onChanged = vi.fn();
    changeRun.mockRejectedValueOnce(
      new HttpError(problem({ status: 404, type: "bank-account-not-found" })),
    );
    renderWithIntl(<BankAccountStatusControl account={account("ACTIVE")} onChanged={onChanged} />);

    fireEvent.change(screen.getByTestId("bank-account-status__select"), {
      target: { value: "INACTIVE" },
    });
    fireEvent.click(screen.getByTestId("bank-account-status__save"));

    expect(await screen.findByTestId("bank-account-status__error")).toBeInTheDocument();
    expect(onChanged).not.toHaveBeenCalled();
  });
});
