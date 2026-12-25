"use client";

import { useEffect, useRef, useState } from "react";
import { useTranslations } from "next-intl";
import type { FieldError } from "react-hook-form";
import Link from "next/link";
import { useRouter } from "next/navigation";
import { container } from "@/context/shared/dependency-injection/infrastructure/Container";
import { CreateBankAccount } from "@/context/backoffice/bankaccount/application/CreateBankAccount";
import { UpdateBankAccount } from "@/context/backoffice/bankaccount/application/UpdateBankAccount";
import type { BankAccountCurrency } from "@/context/backoffice/bankaccount/domain/BankAccount";
import { BankAccountProblemType } from "@/context/backoffice/bankaccount/domain/BankAccountProblemType";
import { HttpError } from "@/context/shared/http-client/domain/HttpError";
import { HttpStatus } from "@/context/shared/http-client/domain/HttpStatus";
import type { ProblemDetails } from "@/context/shared/error/domain/ProblemDetails";
import { useZodForm } from "@/context/shared/validation/infrastructure";
import {
  ALIAS_MAX_LENGTH,
  BANK_ACCOUNT_CURRENCIES,
  BIC_MAX_LENGTH,
  BankAccountSchema,
  HOLDER_NAME_MAX_LENGTH,
  type BankAccountFormValues,
} from "@/context/backoffice/bankaccount/application/schemas/BankAccountSchema";
import { PersistenceAction } from "@/context/shared/view-state/domain/ViewState";
import { FormField, MutationError, SingleLineTextarea, Spinner } from "@/components/erpify";
import { toastNotifier } from "@/context/shared/notification/infrastructure/Toast";
import { Button } from "@/components/ui/button";
import { buttonVariants } from "@/components/ui/button-variants";
import { Input } from "@/components/ui/input";
import { cn } from "@/components/cn";
import { safeHref } from "@/context/shared/navigation/domain/safeHref";
import { useIbanError } from "../../../../bank-accounts/_lib/useIbanError";
import { bankAccountRoutes } from "../_lib/bankAccountRoutes";

/** The two `PersistenceAction` values this form can be in. */
export type BankAccountFormMode =
  typeof PersistenceAction.CREATING | typeof PersistenceAction.UPDATING;

interface BankAccountFormInitial {
  id: string;
  holderName: string;
  iban: string;
  bic: string | null;
  alias: string | null;
  currency: BankAccountCurrency;
}

interface BankAccountFormProps {
  mode: BankAccountFormMode;
  /** Owning bank id — from the route; sent in the create body, never on update. */
  bankId: string;
  initial?: BankAccountFormInitial;
  /**
   * Where Cancel and a successful submit return to. Defaults to the owning
   * bank's nested accounts list; the standalone edit surface overrides it with
   * the cross-bank hub so editing there never strands the user under a bank.
   */
  returnTo?: string;
  /**
   * Edit-only recovery hook for a stale 404 (`bank-account-not-found`): the
   * surface's "Refresh" action calls this so the owning page re-runs its load
   * and lands on the not-found empty state. Create mode never wires it.
   */
  onStaleAccount?: () => void;
}

const SELECT_CLASS =
  "border-border bg-background text-foreground focus-visible:ring-ring h-9 any-pointer-coarse:h-11 w-full rounded-md border px-2 text-sm focus-visible:ring-2 focus-visible:outline-none";

/** The kind of a field error the server sent, whose message is shown as sent. */
const SERVER_ISSUE = "server";

const ACCOUNT_FIELD_NAMES = ["holderName", "iban", "bic", "alias", "currency"] as const;
type AccountFieldName = (typeof ACCOUNT_FIELD_NAMES)[number];
function isAccountFieldName(value: string): value is AccountFieldName {
  return (ACCOUNT_FIELD_NAMES as readonly string[]).includes(value);
}

export function BankAccountForm({
  mode,
  bankId,
  initial,
  returnTo,
  onStaleAccount,
}: Readonly<BankAccountFormProps>) {
  const t = useTranslations("bankAccounts");
  const ibanRule = useIbanError();
  const router = useRouter();
  const [problem, setProblem] = useState<ProblemDetails | null>(null);
  const isCreating = mode === PersistenceAction.CREATING;
  const returnHref = returnTo ?? bankAccountRoutes.list(bankId);

  // Hydration marker: until React attaches the submit handler, a click on the
  // submit button performs a NATIVE GET submission that would leak the form
  // values into the URL. QA waits on this attribute instead of racing it.
  const formRef = useRef<HTMLFormElement>(null);
  useEffect(() => {
    formRef.current?.setAttribute("data-hydrated", "true");
  }, []);

  const {
    register,
    handleSubmit,
    setError,
    formState: { errors, isSubmitting },
  } = useZodForm<BankAccountFormValues>(BankAccountSchema, {
    defaultValues: {
      holderName: initial?.holderName ?? "",
      iban: initial?.iban ?? "",
      bic: initial?.bic ?? "",
      alias: initial?.alias ?? "",
      currency: initial?.currency ?? "EUR",
    },
  });

  const currencyLabels: Record<BankAccountCurrency, string> = { EUR: t("currency.eur") };

  // The schema says which rule a value broke; the sentence is this form's, in the reader's language.
  // A violation the server sent is shown as the server wrote it.
  const errorOf = (
    error: FieldError | undefined,
    sentence: (type: FieldError["type"]) => string | undefined,
  ): string | undefined => {
    if (error === undefined) return undefined;
    return error.type === SERVER_ISSUE ? error.message : sentence(error.type);
  };
  const holderError = errorOf(errors.holderName, (type) =>
    type === "too_big"
      ? t("form.holderTooLong", { max: HOLDER_NAME_MAX_LENGTH })
      : t("form.holderRequired"),
  );
  const ibanError = errorOf(errors.iban, () => ibanRule(errors.iban));
  const bicError = errorOf(errors.bic, (type) =>
    type === "too_big" ? t("form.bicTooLong", { max: BIC_MAX_LENGTH }) : t("form.bicInvalid"),
  );
  const aliasError = errorOf(errors.alias, () => t("form.aliasTooLong", { max: ALIAS_MAX_LENGTH }));
  const currencyError = errorOf(errors.currency, () => t("form.currencyInvalid"));

  const submitting = isSubmitting;

  const handleHttpError = (err: HttpError): void => {
    // Per-field violations arrive on 422 (`validation-failed`, incl. the unique
    // IBAN and the BIC↔IBAN coherence) and on 400 (binding-level); both map onto
    // their field. Anything else (500 / network / a 422 with no violations) is a
    // whole-surface failure.
    const status = err.problem.status;
    const isFieldViolation =
      status === HttpStatus.UNPROCESSABLE_ENTITY || status === HttpStatus.BAD_REQUEST;
    if (!isFieldViolation || !err.problem.violations) {
      setProblem(err.problem);
      return;
    }
    // Map server-side violations onto the same RHF errors object the client
    // validation populates, so the UI surfaces both via `errors[name]?.message`.
    let mappedAny = false;
    let unmappedExist = false;
    for (const violation of err.problem.violations) {
      if (isAccountFieldName(violation.field)) {
        setError(violation.field, { type: SERVER_ISSUE, message: violation.message });
        mappedAny = true;
      } else {
        unmappedExist = true;
      }
    }
    if (!mappedAny || unmappedExist) {
      setProblem(err.problem);
      return;
    }
    setProblem(null);
  };

  const onSubmit = handleSubmit(async (values) => {
    // `bic`/`alias` collapse an empty string to null (clearing the optional) —
    // one test, because "" is already falsy and a second !== "" arm can never be
    // reached. IBAN and BIC are both already canonicalised by the schema. No
    // eager clear here: a previous error stays visible during the retry and is
    // replaced only at the outcome (an explicit clear on success, a new failure
    // through setProblem).
    const bic = values.bic || null;
    const alias = values.alias || null;
    try {
      if (isCreating) {
        const useCase = container.get<CreateBankAccount>("BackOfficeCreateBankAccount");
        await useCase.run({
          bankId,
          holderName: values.holderName,
          iban: values.iban,
          bic,
          alias,
          currency: values.currency,
        });
        setProblem(null);
        toastNotifier.success(t("form.created"), { description: values.holderName });
        router.push(safeHref(returnHref));
        router.refresh();
        return;
      }

      if (!initial) {
        throw new Error("BankAccountForm in edit mode requires `initial`.");
      }

      const useCase = container.get<UpdateBankAccount>("BackOfficeUpdateBankAccount");
      await useCase.run(initial.id, {
        holderName: values.holderName,
        iban: values.iban,
        bic,
        alias,
        currency: values.currency,
      });
      setProblem(null);
      toastNotifier.success(t("form.saved"), { description: values.holderName });
      router.push(safeHref(returnHref));
      router.refresh();
    } catch (err) {
      if (!(err instanceof HttpError)) throw err;
      handleHttpError(err);
    }
  });

  const cancelHref = safeHref(returnHref);
  const idleSubmitLabel = isCreating ? t("form.create") : t("form.save");

  // Typed recovery: a stale 404 on an edit heals by re-running the page load via
  // `onStaleAccount`. Create mode never offers a recovery action.
  const recoveryAction =
    !isCreating && problem?.type === BankAccountProblemType.NOT_FOUND && onStaleAccount ? (
      <Button
        type="button"
        variant="outline"
        size="sm"
        onClick={onStaleAccount}
        aria-label={t("actions.refresh")}
        title={t("actions.refreshHint")}
        data-testid="bank-account-form__mutation-error-refresh"
      >
        {t("actions.refresh")}
      </Button>
    ) : undefined;

  return (
    <form
      ref={formRef}
      onSubmit={onSubmit}
      className="bank-account-form border-border bg-card space-y-4 rounded-lg border p-4"
      data-testid="bank-account-form"
      noValidate
    >
      {problem ? (
        <MutationError
          problem={problem}
          onDismiss={() => setProblem(null)}
          action={recoveryAction}
          testId="bank-account-form__mutation-error"
        />
      ) : null}

      <FormField
        name="holderName"
        label={t("form.holder")}
        required
        error={holderError}
        errorLang={errors.holderName?.type === SERVER_ISSUE ? "en" : undefined}
        helper={t("form.holderHelper")}
      >
        <SingleLineTextarea
          {...register("holderName")}
          autoComplete="off"
          // Dedicated create route: the form is the whole page, so the first field is where the
          // user was already going. The route names itself through `metadata` on its layout,
          // which is what keeps the surface from being anonymous — but that naming does not
          // precede the focus, and the claim that it does would be wrong: `autoFocus` lands in
          // the commit phase while Next's route announcer is a passive effect, and on a direct
          // load the announcer stays silent by design. Edit mode is excluded: there the record
          // loads async, and taking the focus on arrival would be a real context change.
          // eslint-disable-next-line jsx-a11y/no-autofocus
          autoFocus={isCreating}
          data-testid="bank-account-form__holder-name"
        />
      </FormField>

      <FormField
        name="iban"
        label={t("fields.iban")}
        required
        error={ibanError}
        errorLang={errors.iban?.type === SERVER_ISSUE ? "en" : undefined}
        helper={t("form.ibanHelper")}
      >
        <Input
          {...register("iban")}
          autoComplete="off"
          style={{ textTransform: "uppercase" }}
          data-testid="bank-account-form__iban"
        />
      </FormField>

      <FormField
        name="bic"
        label={t("fields.bic")}
        error={bicError}
        errorLang={errors.bic?.type === SERVER_ISSUE ? "en" : undefined}
        helper={t("form.bicHelper")}
      >
        <Input
          {...register("bic")}
          autoComplete="off"
          style={{ textTransform: "uppercase" }}
          data-testid="bank-account-form__bic"
        />
      </FormField>

      <FormField
        name="alias"
        label={t("fields.alias")}
        error={aliasError}
        errorLang={errors.alias?.type === SERVER_ISSUE ? "en" : undefined}
        helper={t("form.aliasHelper")}
      >
        <Input {...register("alias")} autoComplete="off" data-testid="bank-account-form__alias" />
      </FormField>

      <FormField
        name="currency"
        label={t("fields.currency")}
        required
        error={currencyError}
        errorLang={errors.currency?.type === SERVER_ISSUE ? "en" : undefined}
      >
        <select
          className={SELECT_CLASS}
          {...register("currency")}
          data-testid="bank-account-form__currency"
        >
          {BANK_ACCOUNT_CURRENCIES.map((currency) => (
            <option key={currency} value={currency}>
              {currencyLabels[currency]}
            </option>
          ))}
        </select>
      </FormField>

      <footer className="bank-account-form__footer flex flex-col-reverse items-stretch gap-2 pt-2 sm:flex-row sm:items-center sm:justify-end">
        <Link
          href={cancelHref}
          aria-disabled={submitting || undefined}
          aria-label={t("form.cancelName")}
          title={t("form.cancelName")}
          tabIndex={submitting ? -1 : undefined}
          onClick={(event) => {
            if (submitting) event.preventDefault();
          }}
          className={cn(
            buttonVariants({ variant: "ghost", size: "sm" }),
            "w-full sm:w-auto",
            submitting && "pointer-events-none opacity-50",
          )}
        >
          {t("form.cancel")}
        </Link>
        <Button
          type="submit"
          size="sm"
          disabled={submitting}
          data-icon={submitting ? "inline-start" : undefined}
          aria-label={isCreating ? t("form.create") : t("form.saveName")}
          title={isCreating ? t("form.create") : t("form.saveName")}
          className="w-full sm:w-auto"
          data-testid="bank-account-form__submit"
        >
          {submitting ? (
            <>
              <Spinner className="size-3.5" testId="bank-account-form__submit-spinner" />
              {t("form.saving")}
            </>
          ) : (
            idleSubmitLabel
          )}
        </Button>
      </footer>
    </form>
  );
}
