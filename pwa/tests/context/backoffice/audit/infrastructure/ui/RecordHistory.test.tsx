import { beforeEach, describe, expect, it, vi } from "vitest";
import { fireEvent, render, screen, waitFor, within } from "@testing-library/react";
import { container } from "@/context/shared/dependency-injection/infrastructure/Container";
import { RecordHistory } from "@/context/backoffice/audit/infrastructure/ui/RecordHistory";
import { recordHistoryCriteria } from "@/context/backoffice/audit/application/recordHistory";
import { Permission } from "@/context/shared/access/domain/Permission";
import { HttpError } from "@/context/shared/http-client/domain/HttpError";
import type { AuditEntry } from "@/context/backoffice/audit/domain/AuditEntry";
import type { AuditEventDetail } from "@/context/backoffice/audit/domain/AuditChange";
import type { AuditTimelinePage } from "@/context/backoffice/audit/domain/AuditTimelineRepository";
import { WithSession, sessionWith } from "../../../../../app/backoffice/banks/_session";

vi.mock("@/context/shared/dependency-injection/infrastructure/Container", () => ({
  container: { get: vi.fn() },
}));

vi.mock("@/context/shared/observability/infrastructure", () => ({
  telemetry: { error: vi.fn(), warn: vi.fn(), info: vi.fn(), debug: vi.fn() },
}));

const BANK_ID = "0190a001-0000-7000-8000-00000000b001";
const ACTOR_ID = "0190a001-0000-7000-8000-0000000000a1";
const AUDIT_READER = sessionWith([Permission.AUDIT_TRAIL_READ]);
const BANK_WRITER = sessionWith([Permission.BANK_WRITE]);

function entry(id: string, overrides: Partial<AuditEntry> = {}): AuditEntry {
  return {
    id,
    occurredOn: "2026-06-12T12:00:00.000000+00:00",
    level: "change",
    action: "BANK_UPDATED",
    actorType: "user",
    actorId: ACTOR_ID,
    correlationId: "0190a001-0000-7000-8000-0000000000c1",
    resourceType: "Bank",
    resourceId: BANK_ID,
    actorErased: false,
    resourceErased: false,
    ...overrides,
  };
}

function pageOf(entries: AuditEntry[], next: string | null = null): AuditTimelinePage {
  return {
    entries,
    hasNext: next !== null,
    hasPrev: false,
    count: null,
    links: { next, prev: null },
  };
}

const search = vi.fn();
const follow = vi.fn();
const findById = vi.fn();

function renderClosed(session = AUDIT_READER, resourceId = BANK_ID) {
  return render(
    <WithSession session={session}>
      <RecordHistory resourceType="Bank" resourceId={resourceId} testIdPrefix="banks-history" />
    </WithSession>,
  );
}

/** The section as a reader sees it after asking for the history. */
function renderHistory() {
  const view = renderClosed();
  fireEvent.click(screen.getByTestId("banks-history__toggle"));
  return view;
}

beforeEach(() => {
  vi.clearAllMocks();
  vi.mocked(container.get).mockImplementation((key) => {
    if (key === "BackOfficeAuditTimelineRepository") return { search };
    if (key === "BackOfficeAuditTimelineNavigator") return { follow };
    if (key === "BackOfficeAuditEventDetailRepository") return { findById };
    throw new Error(`Unexpected DI token ${String(key)}`);
  });
  search.mockResolvedValue(pageOf([entry("e1"), entry("e2")]));
});

describe("RecordHistory — who gets it", () => {
  it("renders nothing and resolves no repository for a session without auditTrail.read", () => {
    const { container: dom } = renderClosed(BANK_WRITER);

    expect(dom).toBeEmptyDOMElement();
    expect(container.get).not.toHaveBeenCalled();
    expect(search).not.toHaveBeenCalled();
  });

  it("renders nothing and asks nothing when nobody is signed in", () => {
    const { container: dom } = renderClosed(null as never);

    expect(dom).toBeEmptyDOMElement();
    expect(container.get).not.toHaveBeenCalled();
  });

  it("renders nothing and asks nothing for an id that is not a UUID", () => {
    const { container: dom } = renderClosed(AUDIT_READER, "not-a-uuid");

    expect(dom).toBeEmptyDOMElement();
    expect(search).not.toHaveBeenCalled();
  });

  it("starts closed for a session holding the permission, and reads nothing until opened", () => {
    renderClosed();

    const toggle = screen.getByTestId("banks-history__toggle");
    expect(toggle).toHaveAttribute("aria-expanded", "false");
    expect(toggle).toHaveTextContent("Show history");
    expect(container.get).not.toHaveBeenCalled();
    expect(search).not.toHaveBeenCalled();
  });

  it("closes again on a second press, leaving the list out of the page", async () => {
    renderHistory();
    await screen.findByTestId("banks-history__entries");

    fireEvent.click(screen.getByTestId("banks-history__toggle"));

    expect(screen.queryByTestId("banks-history__entries")).toBeNull();
    expect(screen.getByTestId("banks-history__toggle")).toHaveAttribute("aria-expanded", "false");
  });

  it("asks for the record's change rows once the section is opened", async () => {
    renderHistory();

    await screen.findByTestId("banks-history__entries");
    expect(search).toHaveBeenCalledWith(
      recordHistoryCriteria({ resourceType: "Bank", resourceId: BANK_ID }),
    );
  });
});

describe("RecordHistory — the list", () => {
  it("names the section and shows each entry's action, raw token, instant and actor", async () => {
    renderHistory();

    const section = await screen.findByRole("region", { name: "History" });
    const first = await within(section).findByTestId("banks-history__entry-e1");
    expect(within(first).getByText("Bank updated")).toBeInTheDocument();
    expect(within(first).getByText("BANK_UPDATED")).toBeInTheDocument();
    expect(first.querySelector("time")).toHaveAttribute(
      "datetime",
      "2026-06-12T12:00:00.000000+00:00",
    );
    expect(within(first).getByTestId("banks-history__actor-e1")).toHaveTextContent("user");
    expect(screen.getByTestId("banks-history__summary")).toHaveTextContent(
      "Showing all 2 changes.",
    );
  });

  it("shows an erased actor as anonymized, never its leftover id", async () => {
    search.mockResolvedValue(pageOf([entry("e1", { actorErased: true })]));
    renderHistory();

    const actor = await screen.findByTestId("banks-history__actor-e1");
    expect(actor).toHaveAttribute("data-anonymized", "true");
    expect(actor).not.toHaveTextContent(ACTOR_ID.slice(0, 6));
  });

  it("says so when the record has no recorded change", async () => {
    search.mockResolvedValue(pageOf([]));
    renderHistory();

    await waitFor(() =>
      expect(screen.getByTestId("banks-history__summary")).toHaveTextContent(
        "No changes have been recorded for this record.",
      ),
    );
    expect(screen.queryByTestId("banks-history__entries")).toBeNull();
    expect(screen.queryByTestId("banks-history__load-more")).toBeNull();
  });

  it("shows the API's problem with a retry when the first page fails", async () => {
    search.mockRejectedValueOnce(
      new HttpError({
        type: "access-denied",
        title: "Forbidden",
        status: 403,
        instance: "i",
        "correlation-id": "c",
      }),
    );
    renderHistory();

    const retry = await screen.findByTestId("banks-history__retry");
    expect(screen.getByRole("alert")).toHaveAttribute("data-problem-type", "access-denied");

    fireEvent.click(retry);

    expect(await screen.findByTestId("banks-history__entries")).toBeInTheDocument();
    expect(search).toHaveBeenCalledTimes(2);
  });

  it("declares one live region for the whole section, none per entry", async () => {
    renderHistory();

    const section = await screen.findByTestId("banks-history__section");
    await within(section).findByTestId("banks-history__entry-e2");
    expect(within(section).getAllByRole("status")).toHaveLength(1);
    expect(section.querySelectorAll("output")).toHaveLength(1);
    expect(section.querySelector("li output, li [role='status'], li [aria-live]")).toBeNull();
  });
});

describe("RecordHistory — load more", () => {
  it("offers no continuation when the page is the last", async () => {
    renderHistory();

    await screen.findByTestId("banks-history__entries");
    expect(screen.queryByTestId("banks-history__load-more")).toBeNull();
  });

  it("appends the next page under the ones already shown", async () => {
    search.mockResolvedValue(pageOf([entry("e1")], "/api/v1/backoffice/audit/timeline?cursor=abc"));
    follow.mockResolvedValue(pageOf([entry("e2")]));
    renderHistory();

    fireEvent.click(await screen.findByTestId("banks-history__load-more"));

    await screen.findByTestId("banks-history__entry-e2");
    expect(follow).toHaveBeenCalledWith("/api/v1/backoffice/audit/timeline?cursor=abc");
    expect(screen.getByTestId("banks-history__entry-e1")).toBeInTheDocument();
    expect(screen.queryByTestId("banks-history__load-more")).toBeNull();
    expect(screen.getByTestId("banks-history__summary")).toHaveTextContent(
      "Showing all 2 changes.",
    );
  });

  it("keeps the entries and the control when a continuation fails", async () => {
    search.mockResolvedValue(pageOf([entry("e1")], "/next"));
    follow.mockRejectedValue(new Error("offline"));
    renderHistory();

    fireEvent.click(await screen.findByTestId("banks-history__load-more"));

    expect(await screen.findByRole("alert")).toBeInTheDocument();
    expect(screen.getByTestId("banks-history__entry-e1")).toBeInTheDocument();
    expect(screen.getByTestId("banks-history__load-more")).toBeEnabled();
  });
});

describe("RecordHistory — an entry's changes", () => {
  const DETAIL: AuditEventDetail = {
    ...entry("e1"),
    metadata: {
      operation: "UPDATED",
      changes: {
        name: { old: "Acme", new: "Acme Bank" },
        holderName: { old: { __enc__: "c2VhbGVk" }, new: { __enc__: "c2VhbGVkMg" } },
      },
    },
  };

  it("reads no event until its entry is opened", async () => {
    renderHistory();

    await screen.findByTestId("banks-history__entry-e1");
    expect(findById).not.toHaveBeenCalled();
    expect(screen.getByTestId("banks-history__toggle-e1")).toHaveAttribute(
      "aria-expanded",
      "false",
    );
  });

  it("reads that one event on opening and renders its diff, sealed values staying sealed", async () => {
    findById.mockResolvedValue(DETAIL);
    renderHistory();

    const toggle = await screen.findByTestId("banks-history__toggle-e1");
    fireEvent.click(toggle);

    const diff = await screen.findByTestId("banks-history__diff-e1");
    expect(findById).toHaveBeenCalledTimes(1);
    expect(findById).toHaveBeenCalledWith("e1");
    expect(toggle).toHaveAttribute("aria-expanded", "true");
    expect(document.getElementById(toggle.getAttribute("aria-controls") ?? "")).toContainElement(
      diff,
    );
    expect(diff).toHaveTextContent("Acme Bank");
    expect(diff).not.toHaveTextContent("c2VhbGVk");
  });

  it("says a stored diff is unreadable instead of showing an empty one", async () => {
    findById.mockResolvedValue({ ...entry("e1"), metadata: {}, changesUnreadable: true });
    renderHistory();

    fireEvent.click(await screen.findByTestId("banks-history__toggle-e1"));

    expect(await screen.findByTestId("banks-history__diff-e1--unreadable")).toBeInTheDocument();
  });

  it("says the changes could not be loaded, and reads again when reopened", async () => {
    findById.mockRejectedValueOnce(new Error("offline")).mockResolvedValueOnce(DETAIL);
    renderHistory();

    const toggle = await screen.findByTestId("banks-history__toggle-e1");
    fireEvent.click(toggle);
    expect(await screen.findByTestId("banks-history__changes-failed-e1")).toBeInTheDocument();

    fireEvent.click(toggle);
    fireEvent.click(toggle);

    expect(await screen.findByTestId("banks-history__diff-e1")).toBeInTheDocument();
    expect(findById).toHaveBeenCalledTimes(2);
  });
});

describe("RecordHistory — the way to the audit screen", () => {
  it("links to the audit log filtered to this record, without opening the section", () => {
    renderClosed();

    const link = screen.getByTestId("banks-history__audit-link");
    expect(link).toHaveAttribute(
      "href",
      `/backoffice/audit?resourceType=Bank&resourceId=${BANK_ID}`,
    );
  });
});
