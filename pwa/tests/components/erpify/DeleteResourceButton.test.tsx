import { describe, expect, it, vi } from "vitest";
import { act, fireEvent, screen, waitFor } from "@testing-library/react";
import { renderWithIntl } from "../../_intl";
import { DeleteResourceButton } from "@/components/erpify/DeleteResourceButton";
import { HttpError } from "@/context/shared/http-client/domain/HttpError";

const toast = vi.hoisted(() => ({
  success: vi.fn(),
  error: vi.fn(),
  info: vi.fn(),
  warning: vi.fn(),
}));
vi.mock("@/context/shared/notification/infrastructure/Toast", () => ({ toastNotifier: toast }));

describe("DeleteResourceButton", () => {
  /**
   * The confirmation reads as one sentence, so the resource label owns the space before it and the
   * question mark sits flush against it. Asserted on `textContent` rather than through
   * `toHaveTextContent`, which collapses whitespace and would pass over the exact defect this guards:
   * the label and the mark live in different JSX children, and a stray space between them is invisible
   * to every other check in the suite.
   */
  it("renders the confirmation as one sentence, with the mark flush against the label", async () => {
    renderWithIntl(
      <DeleteResourceButton
        id="bank-1"
        resourceLabel="Acme Bank"
        entityNoun="bank"
        testIdPrefix="banks-table"
        onConfirmDelete={vi.fn().mockResolvedValue(undefined)}
        onError={vi.fn()}
      />,
    );

    fireEvent.click(screen.getByTestId("banks-table__delete-button"));

    const description = await screen.findByText(/Are you sure you want to delete/);

    expect(description.textContent).toBe(
      "Are you sure you want to delete Acme Bank? This cannot be undone.",
    );
  });

  it.each([
    ["request-timeout", 0, "It is not known whether the bank was deleted — see error details"],
    ["service-unavailable", 503, "Couldn't delete bank — see error details"],
  ])("after a %s says what is known of the delete", async (type, status, notice) => {
    const onError = vi.fn();
    const problem = { type, title: "t", status, instance: "i", "correlation-id": "c" };
    renderWithIntl(
      <DeleteResourceButton
        id="bank-1"
        resourceLabel="Acme Bank"
        entityNoun="bank"
        testIdPrefix="banks-table"
        onConfirmDelete={vi.fn().mockRejectedValue(new HttpError(problem))}
        onError={onError}
      />,
    );
    fireEvent.click(screen.getByTestId("banks-table__delete-button"));

    fireEvent.click(await screen.findByTestId("banks-table__delete-confirm"));

    await waitFor(() => expect(toast.error).toHaveBeenCalledWith(notice));
    expect(onError).toHaveBeenCalledWith(problem);
  });

  it.each([
    ["request-timeout", 0, "It is not known whether the bank was deleted"],
    ["service-unavailable", 503, "Couldn't delete bank"],
  ])(
    "after a %s that arrives once the screen is gone, names the record and points nowhere",
    async (type, status, notice) => {
      let fail: (reason: unknown) => void = () => undefined;
      const problem = { type, title: "t", status, instance: "i", "correlation-id": "c" };
      const { unmount } = renderWithIntl(
        <DeleteResourceButton
          id="bank-1"
          resourceLabel="Acme Bank"
          entityNoun="bank"
          testIdPrefix="banks-table"
          onConfirmDelete={() =>
            new Promise((_, reject) => {
              fail = reject;
            })
          }
          onError={vi.fn()}
        />,
      );
      fireEvent.click(screen.getByTestId("banks-table__delete-button"));
      fireEvent.click(await screen.findByTestId("banks-table__delete-confirm"));
      unmount();

      await act(async () => fail(new HttpError(problem)));

      expect(toast.error).toHaveBeenLastCalledWith(notice, { description: "Acme Bank" });
    },
  );

  it("asks once when the confirmation is pressed twice in the same instant", async () => {
    const onConfirmDelete = vi.fn().mockReturnValue(new Promise(() => {}));
    renderWithIntl(
      <DeleteResourceButton
        id="bank-1"
        resourceLabel="Acme Bank"
        entityNoun="bank"
        testIdPrefix="banks-table"
        onConfirmDelete={onConfirmDelete}
        onError={vi.fn()}
      />,
    );
    fireEvent.click(screen.getByTestId("banks-table__delete-button"));
    const confirm = await screen.findByTestId("banks-table__delete-confirm");

    act(() => {
      confirm.click();
      confirm.click();
    });

    expect(onConfirmDelete).toHaveBeenCalledTimes(1);
  });
});
