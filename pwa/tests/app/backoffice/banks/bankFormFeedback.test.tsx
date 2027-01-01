import { beforeEach, describe, expect, it, vi } from "vitest";
import { fireEvent, screen, waitFor } from "@testing-library/react";
import { renderWithIntl } from "../../../_intl";
import { BankForm } from "@/app/backoffice/banks/_components/BankForm";
import { Bank } from "@/context/backoffice/bank/domain/Bank";
import { PersistenceAction } from "@/context/shared/view-state/domain/ViewState";
import { toastNotifier } from "@/context/shared/notification/infrastructure/Toast";
import { ACME } from "./_fixtures";

// Same bank as ACME but freshly created, so updatedAt collapses onto createdAt.
const CREATED = Bank.fromPrimitives({ ...ACME, updatedAt: ACME.createdAt });

const mocks = await vi.hoisted(async () => (await import("./_mocks")).bankFormMocks());
vi.mock("next/navigation", () => mocks.navigation);
vi.mock("@/context/shared/dependency-injection/infrastructure/Container", () => mocks.container);
vi.mock("@/context/shared/notification/infrastructure/Toast", () => mocks.toast);

const { push, createRun, updateRun } = mocks;

describe("BankForm — feedback", () => {
  beforeEach(() => {
    vi.clearAllMocks();
  });

  it("shows a success toast with the bank name after create", async () => {
    createRun.mockResolvedValue(CREATED);
    renderWithIntl(<BankForm mode={PersistenceAction.CREATING} />);

    fireEvent.change(screen.getByTestId("bank-form__name"), { target: { value: "Acme Savings" } });
    fireEvent.change(screen.getByTestId("bank-form__short-name"), { target: { value: "ACME" } });
    fireEvent.submit(screen.getByTestId("bank-form"));

    await waitFor(() => {
      expect(toastNotifier.success).toHaveBeenCalledWith("Bank created", {
        description: "Acme Savings",
      });
    });
    expect(push).toHaveBeenCalled();
  });

  it("stays busy from the submit until the page changes, so a saved bank is not sent again", async () => {
    let resolveCreate: (b: Bank) => void = () => {};
    createRun.mockReturnValue(
      new Promise<Bank>((resolve) => {
        resolveCreate = resolve;
      }),
    );
    renderWithIntl(<BankForm mode={PersistenceAction.CREATING} />);

    fireEvent.change(screen.getByTestId("bank-form__name"), { target: { value: "Acme Savings" } });
    fireEvent.change(screen.getByTestId("bank-form__short-name"), { target: { value: "ACME" } });
    fireEvent.submit(screen.getByTestId("bank-form"));

    expect(await screen.findByTestId("bank-form__submit-spinner")).toBeInTheDocument();
    expect(screen.getByTestId("bank-form__submit")).toBeDisabled();

    resolveCreate(CREATED);
    await waitFor(() => expect(push).toHaveBeenCalled());
    expect(screen.getByTestId("bank-form__submit")).toBeDisabled();
    expect(screen.getByTestId("bank-form__submit-spinner")).toBeInTheDocument();
  });

  it("stays busy after an edit until the page changes, so it is not sent again", async () => {
    updateRun.mockResolvedValue(ACME);
    renderWithIntl(<BankForm mode={PersistenceAction.UPDATING} initial={ACME} />);

    fireEvent.change(screen.getByTestId("bank-form__name"), { target: { value: "Acme Bank" } });
    fireEvent.submit(screen.getByTestId("bank-form"));

    await waitFor(() => expect(push).toHaveBeenCalled());
    expect(screen.getByTestId("bank-form__submit")).toBeDisabled();
  });
});
