import type { DateTimeProvider } from "../domain/DateTimeProvider";
import { DateFnsDateTimeProvider } from "./DateFnsDateTimeProvider";

/**
 * The {@link DateTimeProvider} for what depends on no language: parsing, arithmetic, `now()` and
 * `formatToISO`. A date a person reads comes from `useDateTimeProvider()`, which follows the language of
 * the surface it is on; `tests/locale-formatting-boundary.test.ts` refuses this instance for that.
 *
 * Consumers MUST type the import as `DateTimeProvider` (the interface), not
 * as `DateFnsDateTimeProvider`. This keeps the rest of the codebase free of
 * concrete-adapter coupling so the implementation can be swapped.
 */
export const dateTimeProvider: DateTimeProvider = new DateFnsDateTimeProvider();

export type { DateTimeProvider } from "../domain/DateTimeProvider";
export type { AddUnit, DurationUnit } from "../domain/DateTimeProvider";
