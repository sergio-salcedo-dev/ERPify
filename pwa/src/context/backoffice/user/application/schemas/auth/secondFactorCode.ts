import { z } from "zod";

/**
 * The API's ceiling on a second-factor `code` (`ExistingCredential::SECOND_FACTOR_CODE_LENGTH_CEILING`). Only the
 * ceiling is mirrored: whether the value is six digits or a recovery code is the server's question, answered with the
 * same refusal as a wrong code, so the client never grades how close a guess came.
 */
export const SECOND_FACTOR_CODE_MAX_LENGTH = 32;

export const SECOND_FACTOR_CODE_REQUIRED_MESSAGE =
  "Enter the code from your authenticator app, or one of your recovery codes.";

/**
 * Shown on the code field after a request that carried a code failed for another reason: the field is emptied,
 * because a code that reached the server may be spent or counted, and resending it would be refused as a replay.
 */
export const SECOND_FACTOR_CODE_RENEW_MESSAGE =
  "Enter a new code from your authenticator app, or another recovery code — each one works once.";

export const SECOND_FACTOR_CODE_TOO_LONG_MESSAGE = "The code must not exceed 32 characters.";

/**
 * A code that may be asked for: blank is allowed by the schema, because whether a form needs one is decided at run
 * time from the session (see `useSecondFactorProof`), never by a static shape.
 */
export const optionalSecondFactorCodeSchema = z
  .string()
  .max(SECOND_FACTOR_CODE_MAX_LENGTH, SECOND_FACTOR_CODE_TOO_LONG_MESSAGE);

/** A code that is the whole point of the step (the sign-in's second step, the enrolment's confirmation). */
export const requiredSecondFactorCodeSchema = z
  .string()
  .trim()
  .min(1, SECOND_FACTOR_CODE_REQUIRED_MESSAGE)
  .max(SECOND_FACTOR_CODE_MAX_LENGTH, SECOND_FACTOR_CODE_TOO_LONG_MESSAGE);

/** The second step of a sign-in, a reset completion or a recovery redemption: the code alone. */
export const SecondStepCodeSchema = z.object({ code: requiredSecondFactorCodeSchema });
export type SecondStepCodeFormValues = z.infer<typeof SecondStepCodeSchema>;
