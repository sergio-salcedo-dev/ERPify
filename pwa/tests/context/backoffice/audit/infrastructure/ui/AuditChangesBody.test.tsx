import { describe, expect, it, vi } from "vitest";
import { fireEvent, screen } from "@testing-library/react";
import { renderWithIntl } from "../../../../../_intl";
import {
  AuditChangesBody,
  AuditChangesFailure,
} from "@/context/backoffice/audit/infrastructure/ui/AuditChangesBody";
import type { AuditEventDetail } from "@/context/backoffice/audit/domain/AuditChange";

const DETAIL: AuditEventDetail = {
  id: "0190a001-0000-7000-8000-0000000000e1",
  occurredOn: "2026-06-12T12:00:00.000000+00:00",
  level: "change",
  action: "BANK_UPDATED",
  actorType: "system",
  actorId: null,
  correlationId: "0190a001-0000-7000-8000-0000000000c1",
  resourceType: "Bank",
  resourceId: "0190a001-0000-7000-8000-00000000b001",
  actorErased: false,
  resourceErased: false,
  metadata: {},
};

function problem(status: number) {
  return { type: "some-problem", title: "Problem", status, instance: "i", "correlation-id": "c" };
}

describe("AuditChangesBody", () => {
  it("renders the diff under the given test id", () => {
    renderWithIntl(
      <AuditChangesBody
        detail={{ ...DETAIL, metadata: { changes: { name: { old: "Acme", new: "Acme Bank" } } } }}
        testId="surface__diff"
      />,
    );

    expect(screen.getByTestId("surface__diff")).toHaveTextContent("Acme Bank");
  });

  it("says no change record was stored when the event carries none", () => {
    renderWithIntl(<AuditChangesBody detail={DETAIL} testId="surface__diff" />);

    expect(screen.getByTestId("surface__diff--absent")).toHaveTextContent(
      "No change record was stored with this entry.",
    );
  });

  it("says the diff is unreadable rather than empty", () => {
    renderWithIntl(
      <AuditChangesBody detail={{ ...DETAIL, changesUnreadable: true }} testId="surface__diff" />,
    );

    expect(screen.getByTestId("surface__diff--unreadable")).toBeInTheDocument();
    expect(screen.queryByTestId("surface__diff--absent")).toBeNull();
  });
});

describe("AuditChangesFailure", () => {
  it("shows the problem with a retry for a failure that may pass", () => {
    const onRetry = vi.fn();
    renderWithIntl(
      <AuditChangesFailure problem={problem(503)} onRetry={onRetry} testId="surface" />,
    );

    expect(screen.getByRole("alert")).toHaveAttribute("data-problem-status", "503");
    fireEvent.click(screen.getByTestId("surface-retry"));
    expect(onRetry).toHaveBeenCalledTimes(1);
  });

  it("says the change is no longer available for an event that is gone, with no retry", () => {
    renderWithIntl(
      <AuditChangesFailure problem={problem(404)} onRetry={vi.fn()} testId="surface" />,
    );

    expect(screen.getByTestId("surface--gone")).toHaveTextContent(
      "This change is no longer available.",
    );
    expect(screen.queryByTestId("surface-retry")).toBeNull();
  });

  it("shows a forbidden read without a retry", () => {
    renderWithIntl(
      <AuditChangesFailure problem={problem(403)} onRetry={vi.fn()} testId="surface" />,
    );

    expect(screen.getByRole("alert")).toHaveAttribute("data-problem-status", "403");
    expect(screen.queryByTestId("surface-retry")).toBeNull();
  });
});
