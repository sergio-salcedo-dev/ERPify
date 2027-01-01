import { describe, it, expect, beforeEach, vi } from "vitest";
import { act, screen, waitFor, fireEvent } from "@testing-library/react";
import { renderWithIntl } from "../../../_intl";

// The hook resolves its repository from the DI container; mock that boundary so
// the component drives a controllable fake SessionsRepository (no network).
const list = vi.fn();
const revokeOthers = vi.fn();
vi.mock("@/context/shared/dependency-injection/infrastructure/Container", () => ({
  container: {
    get: () => ({
      list: (...args: unknown[]) => list(...args),
      revokeOthers: (...args: unknown[]) => revokeOthers(...args),
    }),
  },
}));

import { MySessions } from "@/context/shared/access/infrastructure/ui/MySessions";
import { REQUEST_TIMEOUT } from "@/context/shared/http-client/domain/HttpClient";
import { HttpError } from "@/context/shared/http-client/domain/HttpError";
import type { SessionSummary } from "@/context/shared/access/domain/SessionSummary";

const CURRENT: SessionSummary = {
  id: "s-1",
  device: "Chrome on macOS",
  createdAt: "2026-07-10T09:00:00.000Z",
  current: true,
};
const OTHER: SessionSummary = {
  id: "s-2",
  device: "Safari on iPhone",
  createdAt: "2026-07-09T18:30:00.000Z",
  current: false,
};

function failure(type: string, status: number): HttpError {
  return new HttpError({
    type,
    title: "Something went wrong.",
    status,
    instance: "i",
    "correlation-id": "c",
  });
}

beforeEach(() => {
  list.mockReset();
  revokeOthers.mockReset();
});

describe("<MySessions>", () => {
  it("lists active sessions and labels the current one 'This device' textually", async () => {
    list.mockResolvedValue([CURRENT, OTHER]);

    renderWithIntl(<MySessions />);

    expect(await screen.findByTestId("my-sessions__row-s-1")).toBeInTheDocument();
    expect(screen.getByTestId("my-sessions__row-s-2")).toBeInTheDocument();
    expect(screen.getByText("Chrome on macOS")).toBeInTheDocument();
    // A textual label, not colour alone.
    expect(screen.getByText("This device")).toBeInTheDocument();
    // Only the current row carries the badge; the other has no per-row close.
    expect(screen.getByTestId("my-sessions__current-s-1")).toBeInTheDocument();
    expect(screen.queryByTestId("my-sessions__current-s-2")).not.toBeInTheDocument();
  });

  it("signs out other devices, then refreshes the list", async () => {
    list.mockResolvedValueOnce([CURRENT, OTHER]).mockResolvedValueOnce([CURRENT]);
    revokeOthers.mockResolvedValue(undefined);

    renderWithIntl(<MySessions />);

    await screen.findByTestId("my-sessions__row-s-2");
    fireEvent.click(screen.getByTestId("my-sessions__revoke-others"));

    await waitFor(() => expect(revokeOthers).toHaveBeenCalledTimes(1));
    await waitFor(() =>
      expect(screen.queryByTestId("my-sessions__row-s-2")).not.toBeInTheDocument(),
    );
    expect(screen.getByTestId("my-sessions__row-s-1")).toBeInTheDocument();
  });

  it("tells a screen reader that the other devices are signed out", async () => {
    list.mockResolvedValueOnce([CURRENT, OTHER]).mockResolvedValueOnce([CURRENT]);
    revokeOthers.mockResolvedValue(undefined);
    renderWithIntl(<MySessions />);
    await screen.findByTestId("my-sessions__row-s-2");

    fireEvent.click(screen.getByTestId("my-sessions__revoke-others"));

    await waitFor(() =>
      expect(document.querySelector("[data-live-announcer]")).toHaveTextContent(
        "The other devices are signed out",
      ),
    );
  });

  it("offers a retry when the sessions cannot be read, and keeps the focus", async () => {
    list
      .mockRejectedValueOnce(
        new HttpError({
          type: "unhandled-exception",
          title: "Something went wrong.",
          status: 500,
          instance: "i",
          "correlation-id": "c",
        }),
      )
      .mockResolvedValueOnce([CURRENT]);
    renderWithIntl(<MySessions />);

    fireEvent.click(await screen.findByTestId("my-sessions__retry"));

    expect(await screen.findByTestId("my-sessions__row-s-1")).toBeInTheDocument();
    expect(screen.getByTestId("my-sessions")).toHaveFocus();
  });

  it("keeps the focus in the section while the button that signs out the others is disabled", async () => {
    list.mockResolvedValueOnce([CURRENT, OTHER]).mockResolvedValueOnce([CURRENT]);
    revokeOthers.mockResolvedValue(undefined);
    renderWithIntl(<MySessions />);
    await screen.findByTestId("my-sessions__row-s-2");

    screen.getByTestId("my-sessions__revoke-others").focus();
    fireEvent.click(screen.getByTestId("my-sessions__revoke-others"));

    await waitFor(() => expect(screen.queryByTestId("my-sessions__row-s-2")).toBeNull());
    expect(screen.getByTestId("my-sessions")).toHaveFocus();
  });

  it("keeps the rows on screen while the list is read again after the sign-out", async () => {
    let answer: (rows: SessionSummary[]) => void = () => {};
    list.mockResolvedValueOnce([CURRENT, OTHER]).mockReturnValueOnce(
      new Promise((resolve) => {
        answer = resolve;
      }),
    );
    revokeOthers.mockResolvedValue(undefined);
    renderWithIntl(<MySessions />);
    await screen.findByTestId("my-sessions__row-s-2");

    fireEvent.click(screen.getByTestId("my-sessions__revoke-others"));
    await waitFor(() => expect(list).toHaveBeenCalledTimes(2));

    expect(screen.getByTestId("my-sessions__row-s-1")).toBeInTheDocument();
    answer([CURRENT]);
    await waitFor(() => expect(screen.queryByTestId("my-sessions__row-s-2")).toBeNull());
  });

  it("asks once when the button is pressed twice in the same instant", async () => {
    list.mockResolvedValue([CURRENT, OTHER]);
    revokeOthers.mockReturnValue(new Promise(() => {}));
    renderWithIntl(<MySessions />);
    await screen.findByTestId("my-sessions__row-s-2");

    const button = screen.getByTestId("my-sessions__revoke-others");
    act(() => {
      button.click();
      button.click();
    });

    expect(revokeOthers).toHaveBeenCalledTimes(1);
  });

  it("says that nobody knows when no answer arrives, and reads the list again", async () => {
    list.mockResolvedValueOnce([CURRENT, OTHER]).mockResolvedValueOnce([CURRENT]);
    revokeOthers.mockRejectedValue(failure(REQUEST_TIMEOUT, 0));
    renderWithIntl(<MySessions />);
    await screen.findByTestId("my-sessions__row-s-2");

    fireEvent.click(screen.getByTestId("my-sessions__revoke-others"));

    expect(await screen.findByTestId("my-sessions__revoke-error")).toHaveTextContent(
      "It is not known whether the other devices were signed out",
    );
    await waitFor(() => expect(screen.queryByTestId("my-sessions__row-s-2")).toBeNull());
  });

  it("waits for the newer list before it sends the reader to it", async () => {
    let answer: (rows: SessionSummary[]) => void = () => {};
    list.mockResolvedValueOnce([CURRENT, OTHER]).mockReturnValueOnce(
      new Promise((resolve) => {
        answer = resolve;
      }),
    );
    revokeOthers.mockRejectedValue(failure(REQUEST_TIMEOUT, 0));
    renderWithIntl(<MySessions />);
    await screen.findByTestId("my-sessions__row-s-2");
    expect(screen.getByTestId("my-sessions")).toHaveAttribute("aria-busy", "false");

    fireEvent.click(screen.getByTestId("my-sessions__revoke-others"));
    await waitFor(() => expect(list).toHaveBeenCalledTimes(2));

    expect(screen.queryByTestId("my-sessions__revoke-error")).toBeNull();
    expect(screen.getByTestId("my-sessions")).toHaveAttribute("aria-busy", "true");

    await act(async () => answer([CURRENT]));
    expect(screen.getByTestId("my-sessions__revoke-error")).toHaveTextContent(
      "Check the list below before you try again.",
    );
    expect(screen.queryByTestId("my-sessions__row-s-2")).toBeNull();
    expect(screen.getByTestId("my-sessions")).toHaveAttribute("aria-busy", "false");
  });

  it("does not send the reader to a list that could not be read either, until it is", async () => {
    list
      .mockResolvedValueOnce([CURRENT, OTHER])
      .mockRejectedValueOnce(failure(REQUEST_TIMEOUT, 0))
      .mockResolvedValueOnce([CURRENT]);
    revokeOthers.mockRejectedValue(failure(REQUEST_TIMEOUT, 0));
    renderWithIntl(<MySessions />);
    await screen.findByTestId("my-sessions__row-s-2");

    fireEvent.click(screen.getByTestId("my-sessions__revoke-others"));

    const error = await screen.findByTestId("my-sessions__revoke-error");
    expect(error).toHaveTextContent("the list could not be read either");
    expect(error).not.toHaveTextContent("Check the list below");

    fireEvent.click(screen.getByTestId("my-sessions__retry"));
    await screen.findByTestId("my-sessions__row-s-1");
    expect(error).toHaveTextContent("Check the list below before you try again.");
  });

  it("tells a refusal in the API's own words and does not read the list again", async () => {
    list.mockResolvedValue([CURRENT, OTHER]);
    revokeOthers.mockRejectedValue(failure("service-unavailable", 503));
    renderWithIntl(<MySessions />);
    await screen.findByTestId("my-sessions__row-s-2");

    fireEvent.click(screen.getByTestId("my-sessions__revoke-others"));

    expect(await screen.findByTestId("my-sessions__revoke-error")).toHaveTextContent(
      "Something went wrong.",
    );
    expect(list).toHaveBeenCalledTimes(1);
  });

  it("shows the whole name of a device, however long", async () => {
    list.mockResolvedValue([{ ...CURRENT, device: "A browser with a long name on a long system" }]);
    renderWithIntl(<MySessions />);

    const device = await screen.findByText("A browser with a long name on a long system");
    expect(device).not.toHaveClass("truncate");
    expect(device).toHaveClass("wrap-anywhere");
  });

  it("disables the revoke action when the current session is the only one", async () => {
    list.mockResolvedValue([CURRENT]);

    renderWithIntl(<MySessions />);

    await screen.findByTestId("my-sessions__row-s-1");
    expect(screen.getByTestId("my-sessions__revoke-others")).toBeDisabled();
    expect(revokeOthers).not.toHaveBeenCalled();
  });
});
