import { describe, expectTypeOf, it } from "vitest";
import type { UserStatusTransition } from "@/context/backoffice/user/domain/ChangeUserStatusRepository";
import type { PasswordProofBody } from "@/context/shared/access/infrastructure/passwordProofBody";
import type {
  ApiOperationId,
  ApiRequestBody,
} from "@/context/shared/http-client/infrastructure/apiContract.generated";

/** Every operation whose body takes a `currentPassword`, read off the contract rather than listed. */
type ProvingOperation = {
  [Id in ApiOperationId]: [ApiRequestBody<Id>] extends [never]
    ? never
    : "currentPassword" extends keyof ApiRequestBody<Id>
      ? Id
      : never;
}[ApiOperationId];

/**
 * Compile-time assertions: `vitest` runs them as no-ops and `tsc` is what fails.
 *
 * `code` is optional on every one of these bodies, so a body that lost or renamed it would still accept what
 * `passwordProofBody` returns: the adapters would compile and the second factor would never arrive.
 */
describe("the routes that re-prove the caller's password", () => {
  it("each name the code exactly as the shared proof body does", () => {
    type Mismatched = {
      [Id in ProvingOperation]: ApiRequestBody<Id> extends { code?: PasswordProofBody["code"] }
        ? "code" extends keyof ApiRequestBody<Id>
          ? never
          : Id
        : Id;
    }[ProvingOperation];

    expectTypeOf<Mismatched>().toEqualTypeOf<never>();
    // The derivation reaches the routes it is about: an empty one would satisfy the line above.
    expectTypeOf<"documents_erase" | "backoffice_user_erase">().toExtend<ProvingOperation>();
  });

  it("move an identity only to the statuses the port offers", () => {
    expectTypeOf<
      ApiRequestBody<"backoffice_user_change_status">["status"]
    >().toEqualTypeOf<UserStatusTransition>();
  });
});
