import { describe, expect, it, vi } from "vitest";
import { MoveBankAccountEvidence } from "@/context/backoffice/bankaccount/application/MoveBankAccountEvidence";

describe("MoveBankAccountEvidence", () => {
  it("moves the link onto the target account through the port and propagates a refusal", async () => {
    const move = vi.fn().mockResolvedValue(undefined);
    const repository = { list: vi.fn(), attach: vi.fn(), move };

    await new MoveBankAccountEvidence(repository).run("account-1", "link-1", "account-2");
    expect(move).toHaveBeenCalledWith("account-1", "link-1", "account-2");

    const refusal = new Error("404");
    move.mockRejectedValueOnce(refusal);
    await expect(
      new MoveBankAccountEvidence(repository).run("account-1", "link-2", "account-2"),
    ).rejects.toBe(refusal);
  });
});
