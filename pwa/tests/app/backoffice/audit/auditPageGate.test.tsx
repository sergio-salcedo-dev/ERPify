import { beforeEach, describe, expect, it, vi } from "vitest";
import { screen, waitFor } from "@testing-library/react";
import { renderWithIntl } from "../../../_intl";
import AuditPage from "@/app/backoffice/audit/page";
import { Permission } from "@/context/shared/access/domain/Permission";
import { BANK_WRITER, WithSession, sessionWith } from "../banks/_session";

const search = vi.hoisted(() => vi.fn());
vi.mock("@/context/shared/dependency-injection/infrastructure/Container", () => ({
  container: {
    get: (token: string) => {
      if (token === "BackOfficeAuditTimelineRepository") return { search };
      if (token === "BackOfficeAuditTimelineNavigator") return { follow: vi.fn() };
      throw new Error(`Unexpected container token: ${token}`);
    },
  },
}));

vi.mock("next/navigation", () => ({
  useRouter: () => ({ replace: vi.fn() }),
  usePathname: () => "/backoffice/audit",
  useSearchParams: () => new URLSearchParams(""),
}));

describe("the audit page and the permission it asks for", () => {
  beforeEach(() => {
    vi.clearAllMocks();
    search.mockResolvedValue({
      entries: [],
      hasNext: false,
      hasPrev: false,
      count: null,
      links: { next: null, prev: null },
    });
  });

  it("denies a session without auditTrail.read and reads nothing", () => {
    renderWithIntl(
      <WithSession session={BANK_WRITER}>
        <AuditPage />
      </WithSession>,
    );

    expect(screen.getByRole("heading", { name: "Access denied" })).toBeInTheDocument();
    expect(screen.queryByRole("heading", { name: "Audit" })).toBeNull();
    expect(search).not.toHaveBeenCalled();
  });

  it("mounts the investigation screen for a session that holds it", async () => {
    renderWithIntl(
      <WithSession session={sessionWith([Permission.AUDIT_TRAIL_READ])}>
        <AuditPage />
      </WithSession>,
    );

    expect(await screen.findByRole("heading", { name: "Audit" })).toBeInTheDocument();
    await waitFor(() => expect(search).toHaveBeenCalledTimes(1));
  });
});
