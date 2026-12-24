import { beforeEach, describe, expect, it, vi } from "vitest";
import { fireEvent, render, screen, waitFor } from "@testing-library/react";
import BankAccountDetailPage from "@/app/backoffice/bank-accounts/[id]/page";
import { BankAccount } from "@/context/backoffice/bankaccount/domain/BankAccount";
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

vi.mock("@/context/backoffice/bankaccount/infrastructure/bankAccountRealtime", async () =>
  (await import("./_mocks")).bankAccountRealtimeMock(),
);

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
    render(<BankAccountDetailPage />);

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
    render(<BankAccountDetailPage />);

    await screen.findByTestId("bank-accounts-detail__holder");
    expect(screen.queryByTestId("bank-accounts-detail-history__section")).toBeNull();
    expect(search).not.toHaveBeenCalled();
  });
});
