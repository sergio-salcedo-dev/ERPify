import { beforeEach, describe, expect, it, vi } from "vitest";
import { fireEvent, screen, waitFor, within } from "@testing-library/react";
import { renderWithIntl } from "../../../../../_intl";
import { container } from "@/context/shared/dependency-injection/infrastructure/Container";
import { RecordHistory } from "@/context/backoffice/audit/infrastructure/ui/RecordHistory";
import { recordHistoryCriteria } from "@/context/backoffice/audit/application/recordHistory";
import { Permission } from "@/context/shared/access/domain/Permission";
import { HttpError } from "@/context/shared/http-client/domain/HttpError";
import type { Session } from "@/context/shared/access/domain/Session";
import type { AuditEntry } from "@/context/backoffice/audit/domain/AuditEntry";
import type { AuditEventDetail } from "@/context/backoffice/audit/domain/AuditChange";
import type { AuditTimelinePage } from "@/context/backoffice/audit/domain/AuditTimelineRepository";
import { WithSession, sessionWith } from "../../../../../app/backoffice/banks/_session";

vi.mock("@/context/shared/dependency-injection/infrastructure/Container", () => ({
  container: { get: vi.fn() },
}));

// The real link drops `prefetch` before the DOM; this one keeps it readable.
vi.mock("next/link", () => ({
  default: ({
    prefetch,
    children,
    ...anchor
  }: React.AnchorHTMLAttributes<HTMLAnchorElement> & { prefetch?: boolean }) => (
    <a data-prefetch={String(prefetch)} {...anchor}>
      {children}
    </a>
  ),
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

function History({
  session,
  resourceId = BANK_ID,
  revision,
}: Readonly<{ session: Session | null; resourceId?: string; revision?: string }>) {
  return (
    <WithSession session={session}>
      <RecordHistory
        resourceType="Bank"
        resourceId={resourceId}
        revision={revision}
        testIdPrefix="banks-history"
      />
    </WithSession>
  );
}

function renderClosed(session: Session | null = AUDIT_READER, resourceId = BANK_ID) {
  return renderWithIntl(<History session={session} resourceId={resourceId} />);
}

function deferred<T>() {
  let resolve: (value: T) => void = () => undefined;
  let reject: (error: unknown) => void = () => undefined;
  const promise = new Promise<T>((res, rej) => {
    resolve = res;
    reject = rej;
  });
  return { promise, resolve, reject };
}

function problem(status: number, type: string) {
  return { type, title: type, status, instance: "i", "correlation-id": "c" };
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
    const { container: dom } = renderClosed(null);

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

  it("hides the list on a second press and shows it again without reading again", async () => {
    renderHistory();
    const list = await screen.findByTestId("banks-history__entries");
    const toggle = screen.getByTestId("banks-history__toggle");

    fireEvent.click(toggle);
    expect(toggle).toHaveAttribute("aria-expanded", "false");
    expect(list).not.toBeVisible();

    fireEvent.click(toggle);
    expect(toggle).toHaveAttribute("aria-expanded", "true");
    expect(screen.getByTestId("banks-history__entries")).toBeVisible();
    expect(search).toHaveBeenCalledTimes(1);
  });

  it("starts a different record over, closed and unread", async () => {
    const view = renderHistory();
    await screen.findByTestId("banks-history__entries");

    view.rerender(
      <History session={AUDIT_READER} resourceId="0190a001-0000-7000-8000-00000000b002" />,
    );

    expect(screen.getByTestId("banks-history__toggle")).toHaveAttribute("aria-expanded", "false");
    expect(screen.queryByTestId("banks-history__entries")).toBeNull();
    expect(search).toHaveBeenCalledTimes(1);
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
    search.mockRejectedValueOnce(new HttpError(problem(503, "service-unavailable")));
    renderHistory();

    const retry = await screen.findByTestId("banks-history__retry");
    expect(screen.getByRole("alert")).toHaveAttribute("data-problem-type", "service-unavailable");

    fireEvent.click(retry);

    expect(await screen.findByTestId("banks-history__entries")).toBeInTheDocument();
    expect(search).toHaveBeenCalledTimes(2);
  });

  it("offers no retry when the read is forbidden, since asking again answers the same", async () => {
    search.mockRejectedValueOnce(new HttpError(problem(403, "access-denied")));
    renderHistory();

    expect(await screen.findByRole("alert")).toHaveAttribute("data-problem-status", "403");
    expect(screen.queryByTestId("banks-history__retry")).toBeNull();
  });

  it("moves the focus to the section's control when a retry is pressed", async () => {
    search.mockRejectedValueOnce(new HttpError(problem(500, "internal-error")));
    renderHistory();

    fireEvent.click(await screen.findByTestId("banks-history__retry"));

    expect(screen.getByTestId("banks-history__toggle")).toHaveFocus();
    await screen.findByTestId("banks-history__entries");
    expect(screen.getByTestId("banks-history__toggle")).toHaveFocus();
  });

  it("says it is loading until the first page arrives", async () => {
    const first = deferred<AuditTimelinePage>();
    search.mockReturnValueOnce(first.promise);
    renderHistory();

    expect(screen.getByTestId("banks-history__summary")).toHaveTextContent("Loading history…");

    first.resolve(pageOf([entry("e1")]));
    await waitFor(() =>
      expect(screen.getByTestId("banks-history__summary")).toHaveTextContent(
        "Showing all 1 change.",
      ),
    );
  });

  it("shows a system actor without an id and an unparseable instant as it was stored", async () => {
    search.mockResolvedValue(
      pageOf([entry("e1", { actorType: "system", actorId: null, occurredOn: "not-a-date" })]),
    );
    renderHistory();

    const first = await screen.findByTestId("banks-history__entry-e1");
    expect(within(first).getByTestId("banks-history__actor-e1")).toHaveTextContent("system");
    expect(within(first).queryByTestId("banks-history__actor-e1-copy")).toBeNull();
    expect(first.querySelector("time")).toHaveTextContent("not-a-date");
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

  it("says more are available, disables the control while it loads, then focuses the first new entry", async () => {
    const more = deferred<AuditTimelinePage>();
    search.mockResolvedValue(pageOf([entry("e1")], "/next"));
    follow.mockReturnValueOnce(more.promise);
    renderHistory();
    const control = await screen.findByTestId("banks-history__load-more");
    expect(screen.getByTestId("banks-history__summary")).toHaveTextContent(
      "Showing the 1 most recent change. Earlier ones are available.",
    );

    fireEvent.click(control);

    expect(control).toBeDisabled();
    expect(control).toHaveTextContent("Loading…");
    expect(screen.getByTestId("banks-history__summary")).toHaveTextContent(
      "Loading earlier changes…",
    );

    more.resolve(pageOf([entry("e2"), entry("e3")]));
    await screen.findByTestId("banks-history__entry-e3");
    expect(screen.getByTestId("banks-history__toggle-e2")).toHaveFocus();
  });

  it("keeps the entries and the control, focused, when the API refuses a continuation", async () => {
    search.mockResolvedValue(pageOf([entry("e1")], "/next"));
    follow.mockRejectedValue(new HttpError(problem(503, "service-unavailable")));
    renderHistory();

    fireEvent.click(await screen.findByTestId("banks-history__load-more"));

    expect(await screen.findByRole("alert")).toHaveAttribute("data-problem-status", "503");
    expect(screen.getByTestId("banks-history__entry-e1")).toBeInTheDocument();
    expect(screen.getByTestId("banks-history__load-more")).toBeEnabled();
    expect(screen.getByTestId("banks-history__load-more")).toHaveFocus();
  });

  it("stops offering a continuation whose link was refused, without showing why in internal words", async () => {
    search.mockResolvedValue(pageOf([entry("e1")], "https://elsewhere.example/next"));
    follow.mockRejectedValue(new Error("Refusing to follow a non-relative pagination link."));
    renderHistory();

    fireEvent.click(await screen.findByTestId("banks-history__load-more"));

    const note = await screen.findByTestId("banks-history__truncated");
    expect(note).toHaveTextContent("Open the audit log to see them.");
    expect(screen.getByTestId("banks-history__audit-link")).toBeInTheDocument();
    expect(screen.queryByTestId("banks-history__load-more")).toBeNull();
    expect(screen.queryByText(/Refusing to follow/)).toBeNull();
    expect(screen.getByTestId("banks-history__toggle")).toHaveFocus();
  });

  it("never claims the list is complete when a page says more exists and names no link", async () => {
    search.mockResolvedValue({ ...pageOf([entry("e1")]), hasNext: true });
    renderHistory();

    await screen.findByTestId("banks-history__truncated");
    const summary = screen.getByTestId("banks-history__summary");
    expect(summary).toHaveTextContent("Showing the 1 most recent change.");
    expect(summary).not.toHaveTextContent("Showing all");
    expect(screen.queryByTestId("banks-history__load-more")).toBeNull();
  });
});

describe("RecordHistory — a record written while its history is open", () => {
  it("keeps the entries, says the record changed, and reads again only when asked", async () => {
    search
      .mockResolvedValueOnce(pageOf([entry("e1")]))
      .mockResolvedValueOnce(pageOf([entry("e2"), entry("e1")]));
    const view = renderWithIntl(
      <History session={AUDIT_READER} revision="2026-06-12T12:00:00+00:00" />,
    );
    fireEvent.click(screen.getByTestId("banks-history__toggle"));
    await screen.findByTestId("banks-history__entry-e1");
    expect(screen.queryByTestId("banks-history__stale")).toBeNull();

    view.rerender(<History session={AUDIT_READER} revision="2026-06-12T12:00:00+00:00" />);
    expect(screen.queryByTestId("banks-history__stale")).toBeNull();

    view.rerender(<History session={AUDIT_READER} revision="2026-06-12T12:07:00+00:00" />);

    expect(screen.getByTestId("banks-history__stale")).toHaveTextContent(
      "This record changed since the history was loaded.",
    );
    expect(screen.getByTestId("banks-history__entry-e1")).toBeInTheDocument();
    expect(screen.getByTestId("banks-history__toggle")).toHaveAttribute("aria-expanded", "true");
    expect(search).toHaveBeenCalledTimes(1);

    fireEvent.click(screen.getByTestId("banks-history__reload"));

    expect(screen.getByTestId("banks-history__toggle")).toHaveFocus();
    await screen.findByTestId("banks-history__entry-e2");
    expect(search).toHaveBeenCalledTimes(2);
    expect(screen.queryByTestId("banks-history__stale")).toBeNull();
  });

  it("raises no notice for a section that was never opened", () => {
    const view = renderWithIntl(<History session={AUDIT_READER} revision="r1" />);

    view.rerender(<History session={AUDIT_READER} revision="r2" />);

    expect(screen.queryByTestId("banks-history__stale")).toBeNull();
    expect(search).not.toHaveBeenCalled();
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

  it("hides and shows an entry's changes without reading the event again", async () => {
    findById.mockResolvedValue(DETAIL);
    renderHistory();
    const toggle = await screen.findByTestId("banks-history__toggle-e1");
    fireEvent.click(toggle);
    const diff = await screen.findByTestId("banks-history__diff-e1");

    fireEvent.click(toggle);
    expect(diff).not.toBeVisible();
    fireEvent.click(toggle);

    expect(screen.getByTestId("banks-history__diff-e1")).toBeVisible();
    expect(findById).toHaveBeenCalledTimes(1);
  });

  it("says it is loading the changes until they arrive", async () => {
    const read = deferred<AuditEventDetail>();
    findById.mockReturnValueOnce(read.promise);
    renderHistory();

    fireEvent.click(await screen.findByTestId("banks-history__toggle-e1"));

    expect(await screen.findByTestId("banks-history__changes-loading-e1")).toHaveTextContent(
      "Loading changes…",
    );
    read.resolve(DETAIL);
    expect(await screen.findByTestId("banks-history__diff-e1")).toBeInTheDocument();
  });

  it("says no change record was stored when the event carries none", async () => {
    findById.mockResolvedValue({ ...entry("e1"), metadata: {} });
    renderHistory();

    fireEvent.click(await screen.findByTestId("banks-history__toggle-e1"));

    expect(await screen.findByTestId("banks-history__diff-e1--absent")).toBeInTheDocument();
  });

  it("shows why the changes could not be read, with a retry that reads once more", async () => {
    findById
      .mockRejectedValueOnce(new HttpError(problem(503, "service-unavailable")))
      .mockResolvedValueOnce(DETAIL);
    renderHistory();

    fireEvent.click(await screen.findByTestId("banks-history__toggle-e1"));
    const failed = await screen.findByTestId("banks-history__changes-e1--failed");
    expect(within(failed).getByRole("alert")).toHaveAttribute("data-problem-status", "503");

    const retry = screen.getByTestId("banks-history__changes-e1-retry");
    retry.focus();
    fireEvent.click(retry);
    expect(screen.getByTestId("banks-history__toggle-e1")).toHaveFocus();

    expect(await screen.findByTestId("banks-history__diff-e1")).toBeInTheDocument();
    expect(findById).toHaveBeenCalledTimes(2);
  });

  it("says a change is no longer available when its event is gone, with nothing to retry", async () => {
    findById.mockRejectedValue(new HttpError(problem(404, "audit-event-not-found")));
    renderHistory();

    fireEvent.click(await screen.findByTestId("banks-history__toggle-e1"));

    expect(await screen.findByTestId("banks-history__changes-e1--gone")).toHaveTextContent(
      "This change is no longer available.",
    );
    expect(screen.queryByTestId("banks-history__changes-e1-retry")).toBeNull();
  });

  it("offers no retry when reading the event is forbidden", async () => {
    findById.mockRejectedValue(new HttpError(problem(403, "access-denied")));
    renderHistory();

    fireEvent.click(await screen.findByTestId("banks-history__toggle-e1"));

    await screen.findByTestId("banks-history__changes-e1--failed");
    expect(screen.queryByTestId("banks-history__changes-e1-retry")).toBeNull();
  });
});

describe("RecordHistory — the way to the audit screen", () => {
  it("links to the audit log filtered to this record, without opening the section", () => {
    renderClosed();

    const link = screen.getByTestId("banks-history__audit-link");
    expect(search).not.toHaveBeenCalled();
    expect(link).toHaveAttribute(
      "href",
      `/backoffice/audit?resourceType=Bank&resourceId=${BANK_ID}`,
    );
  });

  it("does not let the framework fetch the audit screen ahead of a press", () => {
    renderClosed();

    expect(screen.getByTestId("banks-history__audit-link")).toHaveAttribute(
      "data-prefetch",
      "false",
    );
  });
});
