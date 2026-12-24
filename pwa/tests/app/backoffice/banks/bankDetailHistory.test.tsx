import { beforeEach, describe, expect, it, vi } from "vitest";
import { fireEvent, render, screen, waitFor } from "@testing-library/react";
import BankDetailPage from "@/app/backoffice/banks/[id]/page";
import { Bank } from "@/context/backoffice/bank/domain/Bank";
import { recordHistoryCriteria } from "@/context/backoffice/audit/application/recordHistory";
import { Permission } from "@/context/shared/access/domain/Permission";
import { BANK_WRITER, WithSession, sessionWith } from "./_session";

const BANK = Bank.fromPrimitives({
  id: "77777777-7777-4777-8777-777777777777",
  name: "Santander Bank",
  shortName: "SANB",
  createdAt: "2020-01-01T00:00:00.000Z",
  updatedAt: "2020-01-02T00:00:00.000Z",
  accountCount: 0,
});

vi.mock("next/navigation", () => ({
  useParams: () => ({ id: BANK.id }),
  useRouter: () => ({ push: vi.fn() }),
}));

const run = vi.hoisted(() => vi.fn());
const search = vi.hoisted(() => vi.fn());
vi.mock("@/context/shared/dependency-injection/infrastructure/Container", () => ({
  container: {
    get: (token: string) => (token === "BackOfficeAuditTimelineRepository" ? { search } : { run }),
  },
}));

describe("Bank detail — history", () => {
  beforeEach(() => {
    vi.clearAllMocks();
    run.mockResolvedValue(BANK);
    search.mockResolvedValue({
      entries: [],
      hasNext: false,
      hasPrev: false,
      count: null,
      links: { next: null, prev: null },
    });
  });

  it("shows the bank's own history to a session that may read the audit trail", async () => {
    render(
      <WithSession session={sessionWith([Permission.AUDIT_TRAIL_READ])}>
        <BankDetailPage />
      </WithSession>,
    );

    expect(await screen.findByTestId("banks-detail-history__section")).toBeInTheDocument();
    expect(search).not.toHaveBeenCalled();

    fireEvent.click(screen.getByTestId("banks-detail-history__toggle"));

    await waitFor(() => expect(search).toHaveBeenCalledTimes(1));
    expect(search).toHaveBeenCalledWith(
      recordHistoryCriteria({ resourceType: "Bank", resourceId: BANK.id }),
    );
    expect(screen.getByTestId("banks-detail-history__audit-link")).toHaveAttribute(
      "href",
      `/backoffice/audit?resourceType=Bank&resourceId=${BANK.id}`,
    );
  });

  it("leaves the section out and reads no audit row for a session that may not", async () => {
    render(
      <WithSession session={BANK_WRITER}>
        <BankDetailPage />
      </WithSession>,
    );

    await screen.findByTestId("banks-detail__name");
    expect(screen.queryByTestId("banks-detail-history__section")).toBeNull();
    expect(search).not.toHaveBeenCalled();
  });
});
