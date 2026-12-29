"use client";

import { zodResolver } from "@hookform/resolvers/zod";
import {
  useForm,
  type DefaultValues,
  type FieldValues,
  type Resolver,
  type UseFormProps,
  type UseFormReturn,
} from "react-hook-form";
import type { ZodType } from "zod";
import { useUnsavedWork } from "@/context/shared/navigation/application/useUnsavedWork";

/**
 * `useZodForm` is the canonical bridge between a bounded context's Zod
 * schema (e.g. `BankSchema`) and React Hook Form. It exists so that React
 * components stay decoupled from the validation library: the component
 * imports the schema and the inferred TS type from the entity's
 * `application/schemas/` folder, then passes the schema into this hook —
 * it never imports `zod` or `@hookform/resolvers/zod` directly.
 *
 * @example
 * ```tsx
 * import { BankSchema, type BankFormValues } from "@/context/.../schemas/BankSchema";
 * import { useZodForm } from "@/context/shared/validation/infrastructure";
 *
 * const form = useZodForm<BankFormValues>(BankSchema, {
 *   defaultValues: { name: "", shortName: "" },
 * });
 * ```
 *
 * A form somebody has typed into counts as unsaved work while it is mounted, so whoever is about to discard the page can
 * ask first. One passes `losesNothing` when what is typed there is no work: it only searches, or all it holds is a
 * password, and a password is better typed again than left on a screen.
 *
 * Implementation note: zod 4's `ZodType<T>` and the latest
 * `@hookform/resolvers/zod` use slightly different generic shapes for the
 * "input" type, so we cast the schema once at this boundary. The contract
 * with callers is preserved by the explicit `UseFormReturn<TValues>`
 * return type.
 */
export function useZodForm<TValues extends FieldValues>(
  schema: ZodType<TValues>,
  {
    losesNothing = false,
    ...options
  }: Omit<UseFormProps<TValues>, "resolver"> & {
    defaultValues?: DefaultValues<TValues>;
    losesNothing?: boolean;
  } = {},
): UseFormReturn<TValues> {
  // eslint-disable-next-line @typescript-eslint/no-explicit-any
  const resolver = zodResolver(schema as any) as unknown as Resolver<TValues>;
  const form = useForm<TValues>({
    mode: "onSubmit",
    reValidateMode: "onChange",
    ...options,
    resolver,
  });
  useUnsavedWork(form.formState.isDirty && !losesNothing);
  return form;
}
