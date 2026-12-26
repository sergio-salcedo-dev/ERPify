import { describe, expectTypeOf, it } from "vitest";
import type { BankPrimitives } from "@/context/backoffice/bank/domain/Bank";
import type { BankInput } from "@/context/backoffice/bank/domain/BankRepository";
import type { UploadedImage } from "@/context/shared/images/domain/ImageUploader";
import type {
  ApiRequestBody,
  ApiResponseBody,
} from "@/context/shared/http-client/infrastructure/apiContract.generated";

/**
 * The bank adapter's claim, stated where nothing else can soften it: what the API's generated
 * contract says a bank is, on each of its JSON operations, is what the domain reads and
 * writes.
 *
 * These are compile-time assertions. `vitest` runs them as no-ops; `tsc` — which type-checks this
 * directory as part of `make pwa.quality` — is what fails when the API renames, retypes or drops a
 * member and the generated module is regenerated. The adapter's own code would fail too, but
 * through whichever line happened to touch the member; this file fails by name.
 */
describe("the bank operations of the generated API contract", () => {
  it("answers a read with what the domain's primitives are built from", () => {
    expectTypeOf<ApiResponseBody<"backoffice_bank_get", 200>["data"]>().toExtend<BankPrimitives>();
    expectTypeOf<
      ApiResponseBody<"backoffice_bank_search", 200>["data"][number]
    >().toExtend<BankPrimitives>();
  });

  it("answers a write with the narrow view: no count, no logo", () => {
    type Written = Omit<BankPrimitives, "accountCount" | "logoImageId">;

    expectTypeOf<ApiResponseBody<"backoffice_bank_create", 201>["data"]>().toEqualTypeOf<Written>();
    expectTypeOf<ApiResponseBody<"backoffice_bank_update", 200>["data"]>().toEqualTypeOf<Written>();
  });

  it("takes exactly the members the domain input carries", () => {
    expectTypeOf<ApiRequestBody<"backoffice_bank_create">>().toEqualTypeOf<BankInput>();
    expectTypeOf<ApiRequestBody<"backoffice_bank_update">>().toEqualTypeOf<BankInput>();
  });

  it("answers the total and the logo write bare, with no envelope", () => {
    expectTypeOf<ApiResponseBody<"backoffice_bank_count", 200>>().toEqualTypeOf<{
      total: number;
    }>();
    expectTypeOf<ApiResponseBody<"backoffice_bank_logo_set", 200>>().toExtend<UploadedImage>();
  });

  it("pages a search with the envelope the domain page carries", () => {
    expectTypeOf<ApiResponseBody<"backoffice_bank_search", 200>["pagination"]>().toEqualTypeOf<{
      hasNext: boolean;
      hasPrev: boolean;
      count: number | null;
      links: { next: string | null; prev: string | null };
    }>();
  });
});
