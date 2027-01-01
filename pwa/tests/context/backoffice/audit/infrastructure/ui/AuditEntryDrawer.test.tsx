import { describe, expect, it, vi } from "vitest";
import { fireEvent, screen } from "@testing-library/react";
import { renderWithIntl } from "../../../../../_intl";
import { AuditEntryDrawer } from "@/context/backoffice/audit/infrastructure/ui/AuditEntryDrawer";
import type { AuditEntry } from "@/context/backoffice/audit/domain/AuditEntry";

const ENTRY: AuditEntry = {
  id: "019f0691-2b5b-731e-9509-3470576159d6",
  occurredOn: "2026-06-12T12:04:31.118402+00:00",
  level: "security",
  action: "ACCESS_DENIED",
  actorType: "api_key",
  actorId: "019f0427-61f7-71d6-ae8f-b91d41227c29",
  correlationId: "019f0691-2aeb-7377-ba2d-1c9666c9ab90",
  resourceType: "BankAccount",
  resourceId: "019f0360-f3a4-7864-b0cc-0d41a56bf855",
  actorErased: false,
  resourceErased: false,
};

describe("AuditEntryDrawer", () => {
  it("renders the humanized action title with the raw token preserved", () => {
    renderWithIntl(<AuditEntryDrawer entry={ENTRY} open onClose={vi.fn()} />);
    // Appears as the drawer title and as the «Acción» field value.
    expect(screen.getAllByText("Access denied").length).toBeGreaterThan(0);
    expect(screen.getAllByText("ACCESS_DENIED").length).toBeGreaterThan(0);
  });

  it("says the detail is loading while it is read, and that the IP and the user agent are not shown", () => {
    renderWithIntl(<AuditEntryDrawer entry={ENTRY} open onClose={vi.fn()} />);

    expect(screen.getByTestId("audit-entry-drawer__pending")).toHaveTextContent("Loading…");
    const withheld = screen.getAllByTestId("audit-entry-drawer__withheld");
    expect(withheld).toHaveLength(2);
    for (const note of withheld) expect(note).toHaveTextContent("Not shown in this view");
    expect(screen.queryByText("[REDACTED]")).toBeNull();
  });

  it("offers the correlation pivot only for an entry that carries a correlation id", () => {
    const onFollowCorrelation = vi.fn();
    const { rerender } = renderWithIntl(
      <AuditEntryDrawer
        entry={ENTRY}
        open
        onClose={vi.fn()}
        onFollowCorrelation={onFollowCorrelation}
      />,
    );
    expect(screen.getByTestId("audit-entry-drawer__follow-correlation")).toBeInTheDocument();
    expect(screen.getByRole("button", { name: /copy correlation/i })).toBeInTheDocument();

    rerender(
      <AuditEntryDrawer
        entry={{ ...ENTRY, correlationId: null }}
        open
        onClose={vi.fn()}
        onFollowCorrelation={onFollowCorrelation}
      />,
    );
    expect(screen.queryByTestId("audit-entry-drawer__follow-correlation")).toBeNull();
    expect(screen.queryByRole("button", { name: /copy correlation/i })).toBeNull();
  });

  it("shows why the detail could not be read instead of a slot that waits for ever", () => {
    const onRetryDetail = vi.fn();
    const changeEntry: AuditEntry = { ...ENTRY, level: "change", action: "BANK_UPDATED" };
    renderWithIntl(
      <AuditEntryDrawer
        entry={changeEntry}
        open
        onClose={vi.fn()}
        detailProblem={{
          type: "service-unavailable",
          title: "Service unavailable",
          status: 503,
          instance: "i",
          "correlation-id": "c",
        }}
        onRetryDetail={onRetryDetail}
      />,
    );

    // Explained once, where the diff would be; the metadata says it is missing and never that it is on its way.
    expect(screen.getAllByTestId("audit-entry-drawer__detail--failed")).toHaveLength(1);
    expect(screen.getByTestId("audit-entry-drawer__unread")).toHaveTextContent("Could not be read");
    expect(screen.queryByTestId("audit-entry-drawer__pending")).toBeNull();
    const retry = screen.getByTestId("audit-entry-drawer__detail-retry");
    retry.focus();
    fireEvent.click(retry);
    expect(onRetryDetail).toHaveBeenCalledTimes(1);
    // The button leaves with the failure, so the section it was in takes the focus.
    expect(screen.getByRole("region", { name: "Changes" })).toHaveFocus();
  });

  it("shows a failed detail under Metadata for an entry that has no Changes section", () => {
    renderWithIntl(
      <AuditEntryDrawer
        entry={ENTRY}
        open
        onClose={vi.fn()}
        detailProblem={{
          type: "audit-event-not-found",
          title: "Not found",
          status: 404,
          instance: "i",
          "correlation-id": "c",
        }}
      />,
    );

    expect(screen.getByTestId("audit-entry-drawer__detail--gone")).toBeInTheDocument();
    expect(screen.queryByTestId("audit-entry-drawer__pending")).toBeNull();
  });

  it("gives the focus to Metadata on a retry for an entry that has no Changes section", () => {
    const onRetryDetail = vi.fn();
    renderWithIntl(
      <AuditEntryDrawer
        entry={ENTRY}
        open
        onClose={vi.fn()}
        detailProblem={{
          type: "service-unavailable",
          title: "Service unavailable",
          status: 503,
          instance: "i",
          "correlation-id": "c",
        }}
        onRetryDetail={onRetryDetail}
      />,
    );

    const retry = screen.getByTestId("audit-entry-drawer__detail-retry");
    retry.focus();
    fireEvent.click(retry);
    expect(onRetryDetail).toHaveBeenCalledTimes(1);
    expect(screen.getByRole("region", { name: "Metadata" })).toHaveFocus();
  });

  it("renders the field-by-field diff for a change entry from a supplied detail", () => {
    const changeEntry: AuditEntry = {
      ...ENTRY,
      level: "change",
      action: "BANK_UPDATED",
      resourceType: "Bank",
    };
    renderWithIntl(
      <AuditEntryDrawer
        entry={changeEntry}
        open
        onClose={vi.fn()}
        detail={{
          ...changeEntry,
          metadata: { changes: { name: { old: "BBVA", new: "BBVA S.A." } } },
        }}
      />,
    );
    expect(screen.getByTestId("audit-entry-drawer__diff")).toBeInTheDocument();
    expect(screen.getByText("BBVA")).toBeInTheDocument();
    expect(screen.getByText("BBVA S.A.")).toBeInTheDocument();
  });

  it("says the diff is unreadable, never that nothing changed, when the stored changes was not a diff", () => {
    const changeEntry: AuditEntry = {
      ...ENTRY,
      level: "change",
      action: "BANK_UPDATED",
      resourceType: "Bank",
    };
    renderWithIntl(
      <AuditEntryDrawer
        entry={changeEntry}
        open
        onClose={vi.fn()}
        detail={{ ...changeEntry, metadata: { operation: "UPDATED" }, changesUnreadable: true }}
      />,
    );

    expect(screen.getByTestId("audit-entry-drawer__diff--unreadable")).toHaveTextContent(
      "Diff unavailable — this change record cannot be shown.",
    );
    expect(screen.queryByTestId("audit-entry-drawer__diff")).not.toBeInTheDocument();
    // No snapshot header is drawn for an unreadable diff, so the write kind stays in Metadata.
    expect(screen.getByText(/"operation": "UPDATED"/)).toBeInTheDocument();
    expect(screen.queryByText("No changes recorded")).not.toBeInTheDocument();
  });

  it("says no change record was stored, never that nothing changed, when a change entry carries no changes", () => {
    const changeEntry: AuditEntry = {
      ...ENTRY,
      level: "change",
      action: "BANK_UPDATED",
      resourceType: "Bank",
    };
    renderWithIntl(
      <AuditEntryDrawer
        entry={changeEntry}
        open
        onClose={vi.fn()}
        detail={{ ...changeEntry, metadata: { operation: "UPDATED" } }}
      />,
    );

    expect(screen.getByTestId("audit-entry-drawer__diff--absent")).toHaveTextContent(
      "No change record was stored with this entry.",
    );
    expect(screen.queryByText("No changes recorded")).not.toBeInTheDocument();
  });

  it("still names an unreadable changes on an entry that is not a change, where no Changes section exists", () => {
    renderWithIntl(
      <AuditEntryDrawer
        entry={ENTRY}
        open
        onClose={vi.fn()}
        detail={{
          ...ENTRY,
          metadata: { route: "backoffice_bank_update" },
          changesUnreadable: true,
        }}
      />,
    );

    expect(screen.getByTestId("audit-entry-drawer__diff--unreadable")).toBeInTheDocument();
    expect(screen.queryByTestId("audit-entry-drawer__diff")).not.toBeInTheDocument();
  });

  it("still reports a legitimately empty diff as no changes recorded", () => {
    const changeEntry: AuditEntry = {
      ...ENTRY,
      level: "change",
      action: "BANK_UPDATED",
      resourceType: "Bank",
    };
    renderWithIntl(
      <AuditEntryDrawer
        entry={changeEntry}
        open
        onClose={vi.fn()}
        detail={{ ...changeEntry, metadata: { changes: {}, operation: "UPDATED" } }}
      />,
    );

    expect(screen.getByText("No changes recorded")).toBeInTheDocument();
    expect(screen.queryByTestId("audit-entry-drawer__diff--unreadable")).not.toBeInTheDocument();
  });

  it("wires metadata.operation into the diff's snapshot header and excludes it from Metadata", () => {
    const changeEntry: AuditEntry = {
      ...ENTRY,
      level: "change",
      action: "BANK_CREATED",
      resourceType: "Bank",
    };
    renderWithIntl(
      <AuditEntryDrawer
        entry={changeEntry}
        open
        onClose={vi.fn()}
        detail={{
          ...changeEntry,
          metadata: {
            changes: { name: { old: null, new: "BBVA" } },
            operation: "CREATED",
            correlationSource: "onFlush",
          },
        }}
      />,
    );

    expect(screen.getByText("Initial state")).toBeInTheDocument();
    expect(screen.queryByText(/"operation"/)).not.toBeInTheDocument();
    expect(screen.getByText(/"correlationSource"/)).toBeInTheDocument();
  });

  it("exposes query pivots that fire their callbacks (the keyboard-complete path)", () => {
    const onFollowActor = vi.fn();
    const onFollowCorrelation = vi.fn();
    const onFollowResource = vi.fn();
    renderWithIntl(
      <AuditEntryDrawer
        entry={ENTRY}
        open
        onClose={vi.fn()}
        onFollowActor={onFollowActor}
        onFollowCorrelation={onFollowCorrelation}
        onFollowResource={onFollowResource}
      />,
    );
    fireEvent.click(screen.getByTestId("audit-entry-drawer__follow-actor"));
    fireEvent.click(screen.getByTestId("audit-entry-drawer__follow-correlation"));
    fireEvent.click(screen.getByTestId("audit-entry-drawer__follow-resource"));
    expect(onFollowActor).toHaveBeenCalledWith(ENTRY);
    expect(onFollowCorrelation).toHaveBeenCalledWith(ENTRY);
    expect(onFollowResource).toHaveBeenCalledWith(ENTRY);
  });

  it("offers no follow-actor pivot for an anonymized actor (random UUID is not identity)", () => {
    renderWithIntl(
      <AuditEntryDrawer
        entry={{ ...ENTRY, actorErased: true }}
        open
        onClose={vi.fn()}
        onFollowActor={vi.fn()}
      />,
    );
    expect(screen.queryByTestId("audit-entry-drawer__follow-actor")).toBeNull();
  });

  it("offers no follow-resource pivot for an anonymized resource (random UUID is not identity)", () => {
    // The compliance row of an identity erasure is exactly this shape: it names the erased subject as its
    // resource and the anonymiser rewrites that id to a pseudonym in the same transaction. Offering the
    // pivot would filter the trail by an identity that denotes nobody, presented as a live reference.
    renderWithIntl(
      <AuditEntryDrawer
        entry={{ ...ENTRY, resourceErased: true }}
        open
        onClose={vi.fn()}
        onFollowResource={vi.fn()}
      />,
    );
    expect(screen.queryByTestId("audit-entry-drawer__follow-resource")).toBeNull();
  });

  it("renders an erased resource as its legal state, never as an id", () => {
    // Suppressing the pivot is not enough on its own: the field still rendered the pseudonym in a
    // `<code>` beside a copy button, so the id an operator pastes into a ticket denotes nobody.
    renderWithIntl(
      <AuditEntryDrawer entry={{ ...ENTRY, resourceErased: true }} open onClose={vi.fn()} />,
    );
    expect(screen.getByText("anonymized (GDPR)")).toBeInTheDocument();
    expect(screen.queryByText(ENTRY.resourceId as string)).toBeNull();
    expect(screen.queryByTitle("Copy resource id")).toBeNull();
  });

  it("copies the entry id", () => {
    renderWithIntl(<AuditEntryDrawer entry={ENTRY} open onClose={vi.fn()} />);
    expect(screen.getByTestId("audit-entry-drawer__copy-id")).toBeInTheDocument();
  });
});
