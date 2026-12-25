import { beforeEach, describe, expect, it, vi } from "vitest";
import { act, fireEvent, screen, waitFor } from "@testing-library/react";
import { renderWithIntl } from "../../../_intl";
import BankAccountDetailPage from "@/app/backoffice/bank-accounts/[id]/page";
import { BankAccount } from "@/context/backoffice/bankaccount/domain/BankAccount";
import type { BankAccountRealtimeEvent } from "@/context/backoffice/bankaccount/infrastructure/bankAccountRealtime";
import { recordHistoryCriteria } from "@/context/backoffice/audit/application/recordHistory";

const ACCOUNT_ID = vi.hoisted(() => "aaaaaaaa-aaaa-4aaa-8aaa-000000000001");

const ACCOUNT = BankAccount.fromPrimitives({
  id: ACCOUNT_ID,
  holderName: "Alice Holder",
  iban: "ES9121000418450200051332",
  bic: null,
  alias: null,
  currency: "EUR",
  status: "ACTIVE",
  bankId: "11111111-1111-4111-8111-111111111111",
  createdAt: "2026-01-01T10:00:00Z",
  updatedAt: "2026-02-01T10:00:00Z",
});

vi.mock("next/navigation", async () =>
  (await import("./_mocks")).routerMock({}, { id: ACCOUNT_ID }),
);

const run = vi.hoisted(() => vi.fn());
const search = vi.hoisted(() => vi.fn());
vi.mock("@/context/shared/dependency-injection/infrastructure/Container", async () =>
  (await import("./_mocks")).containerMock({
    BackOfficeFindBankAccount: { run },
    BackOfficeAuditTimelineRepository: { search },
  }),
);

vi.mock("@/context/shared/notification/infrastructure/Toast", async () =>
  (await import("./_mocks")).toastNotifierMock(),
);

const HELD = vi.hoisted((): string[] => []);
vi.mock("@/context/shared/access/application/useCan", async () =>
  (await import("./_mocks")).useCanMock(HELD),
);

const realtime = vi.hoisted(() => ({
  onUpdated: undefined as ((event: BankAccountRealtimeEvent) => void) | undefined,
}));
vi.mock("@/context/backoffice/bankaccount/infrastructure/bankAccountRealtime", async () =>
  (await import("./_mocks")).bankAccountRealtimeMock((handlers) => {
    realtime.onUpdated = handlers.onUpdated;
  }),
);

/** Another client's write: the page refetches the account, which comes back with `updatedAt`. */
async function remoteWrite(updatedAt: string): Promise<void> {
  const fetchesBefore = run.mock.calls.length;
  run.mockResolvedValue(BankAccount.fromPrimitives({ ...ACCOUNT, updatedAt }));
  await act(async () => {
    realtime.onUpdated?.({ kind: "updated", id: ACCOUNT_ID, bankId: ACCOUNT.bankId ?? "" });
  });
  await waitFor(() => expect(run.mock.calls.length).toBeGreaterThan(fetchesBefore));
}

describe("BankAccountDetailPage — history", () => {
  beforeEach(() => {
    vi.clearAllMocks();
    HELD.splice(0, HELD.length);
    run.mockResolvedValue(ACCOUNT);
    search.mockResolvedValue({
      entries: [],
      hasNext: false,
      hasPrev: false,
      count: null,
      links: { next: null, prev: null },
    });
  });

  it("shows the account's own history to a session that may read the audit trail", async () => {
    HELD.push("auditTrail.read");
    renderWithIntl(<BankAccountDetailPage />);

    expect(await screen.findByTestId("bank-accounts-detail-history__section")).toBeInTheDocument();
    expect(search).not.toHaveBeenCalled();

    fireEvent.click(screen.getByTestId("bank-accounts-detail-history__toggle"));

    await waitFor(() => expect(search).toHaveBeenCalledTimes(1));
    expect(search).toHaveBeenCalledWith(
      recordHistoryCriteria({ resourceType: "BankAccount", resourceId: ACCOUNT_ID }),
    );
    expect(screen.getByTestId("bank-accounts-detail-history__audit-link")).toHaveAttribute(
      "href",
      `/backoffice/audit?resourceType=BankAccount&resourceId=${ACCOUNT_ID}`,
    );
  });

  it("leaves the section out and reads no audit row for a session that may not", async () => {
    renderWithIntl(<BankAccountDetailPage />);

    await screen.findByTestId("bank-accounts-detail__holder");
    expect(screen.queryByTestId("bank-accounts-detail-history__section")).toBeNull();
    expect(search).not.toHaveBeenCalled();
  });

  it("keeps an open history through a remote write, says so, and reads again only on Reload", async () => {
    HELD.push("auditTrail.read");
    search.mockResolvedValue({
      entries: [
        {
          id: "0190a001-0000-7000-8000-0000000000e1",
          occurredOn: "2026-06-12T12:00:00.000000+00:00",
          level: "change",
          action: "BANK_ACCOUNT_UPDATED",
          actorType: "system",
          actorId: null,
          correlationId: "0190a001-0000-7000-8000-0000000000c1",
          resourceType: "BankAccount",
          resourceId: ACCOUNT_ID,
          actorErased: false,
          resourceErased: false,
        },
      ],
      hasNext: false,
      hasPrev: false,
      count: null,
      links: { next: null, prev: null },
    });
    renderWithIntl(<BankAccountDetailPage />);
    fireEvent.click(await screen.findByTestId("bank-accounts-detail-history__toggle"));
    await screen.findByTestId("bank-accounts-detail-history__entries");

    await remoteWrite("2026-02-01T10:00:00Z");
    expect(screen.queryByTestId("bank-accounts-detail-history__stale")).toBeNull();
    expect(search).toHaveBeenCalledTimes(1);

    await remoteWrite("2026-02-01T10:05:00Z");

    expect(await screen.findByTestId("bank-accounts-detail-history__stale")).toBeInTheDocument();
    expect(screen.getByTestId("bank-accounts-detail-history__entries")).toBeVisible();
    expect(search).toHaveBeenCalledTimes(1);

    fireEvent.click(screen.getByTestId("bank-accounts-detail-history__reload"));

    await waitFor(() => expect(search).toHaveBeenCalledTimes(2));
    await waitFor(() =>
      expect(screen.queryByTestId("bank-accounts-detail-history__stale")).toBeNull(),
    );
  });
});
