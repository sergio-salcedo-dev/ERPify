import { describe, expect, it, vi } from "vitest";
import { DetachBankAccountEvidence } from "@/context/backoffice/bankaccount/application/DetachBankAccountEvidence";

describe("DetachBankAccountEvidence", () => {
  it("detaches the link through the port and propagates a refusal", async () => {
    const detach = vi.fn().mockResolvedValue(undefined);
    const repository = { list: vi.fn(), attach: vi.fn(), detach };

    await new DetachBankAccountEvidence(repository).run("account-1", "link-1");
    expect(detach).toHaveBeenCalledWith("account-1", "link-1");

    const refusal = new Error("404");
    detach.mockRejectedValueOnce(refusal);
    await expect(new DetachBankAccountEvidence(repository).run("account-1", "link-2")).rejects.toBe(
      refusal,
    );
  });
});
