"use client";

import type { FieldError, FieldErrors } from "react-hook-form";
import { useEffect, useRef, useState } from "react";
import { useTranslations } from "next-intl";
import Link from "next/link";
import { useRouter } from "next/navigation";
import { container } from "@/context/shared/dependency-injection/infrastructure/Container";
import { CreateBank } from "@/context/backoffice/bank/application/CreateBank";
import { UpdateBank } from "@/context/backoffice/bank/application/UpdateBank";
import { HttpError } from "@/context/shared/http-client/domain/HttpError";
import type { ProblemDetails } from "@/context/shared/error/domain/ProblemDetails";
import { useZodForm } from "@/context/shared/validation/infrastructure";
import {
  BANK_NAME_MAX_LENGTH,
  BANK_SHORT_NAME_MAX_LENGTH,
  BankSchema,
  type BankFormValues,
} from "@/context/backoffice/bank/application/schemas/BankSchema";
import { PersistenceAction } from "@/context/shared/view-state/domain/ViewState";
import {
  FormField,
  MutationError,
  unknownOutcomeWords,
  SERVER_ISSUE,
  SingleLineTextarea,
  Spinner,
  serverViolationError,
  type SurfaceWords,
} from "@/components/erpify";
import { BankProblemType } from "@/context/backoffice/bank/domain/BankProblemType";
import { toastNotifier } from "@/context/shared/notification/infrastructure/Toast";
import { Button } from "@/components/ui/button";
import { buttonVariants } from "@/components/ui/button-variants";
import { Input } from "@/components/ui/input";
import { cn } from "@/components/cn";
import { safeHref } from "@/context/shared/navigation/domain/safeHref";
import { HttpStatus } from "@/context/shared/http-client/domain/HttpStatus";
import { bankRoutes } from "../_lib/bankRoutes";

/** The two `PersistenceAction` values this form can be in. */
export type BankFormMode = typeof PersistenceAction.CREATING | typeof PersistenceAction.UPDATING;

interface BankFormInitial {
  id: string;
  name: string;
  shortName: string;
}

interface BankFormProps {
  mode: BankFormMode;
  initial?: BankFormInitial;
  /**
   * Edit-only recovery hook for a stale 404 (`bank-not-found`): the surface's
   * "Refresh" action calls this so the owning page can re-run its load and land
   * on the not-found empty state. Create mode never wires it.
   */
  onStaleBank?: () => void;
}

/** The n/255 counter appears once the name reaches 80% of the limit. */
const NAME_COUNTER_THRESHOLD = Math.floor(BANK_NAME_MAX_LENGTH * 0.8);

const BANK_FIELD_NAMES = ["name", "shortName"] as const;
type BankFieldName = (typeof BANK_FIELD_NAMES)[number];

function isBankFieldName(value: string): value is BankFieldName {
  return (BANK_FIELD_NAMES as readonly string[]).includes(value);
}

type ShownFieldError = string | FieldError | undefined;

/** A violation the server sent as it wrote it; the sentence for a broken rule of the schema otherwise. */
function shownFieldError(
  issue: FieldError | undefined,
  tooLong: string,
  required: string,
): ShownFieldError {
  if (issue === undefined || issue.type === SERVER_ISSUE) return issue;
  return issue.type === "too_big" ? tooLong : required;
}

/** The schema says which rule a value broke; the sentence is this form's, in the reader's language. */
function useBankFieldErrors(
  errors: FieldErrors<BankFormValues>,
): Readonly<Record<BankFieldName, ShownFieldError>> {
  const t = useTranslations("banks");
  return {
    name: shownFieldError(
      errors.name,
      t("form.nameTooLong", { max: BANK_NAME_MAX_LENGTH }),
      t("form.nameRequired"),
    ),
    shortName: shownFieldError(
      errors.shortName,
      t("form.codeTooLong", { max: BANK_SHORT_NAME_MAX_LENGTH }),
      t("form.codeRequired"),
    ),
  };
}

/** A new bank may be there already; a save can be repeated with the same values. */
function useUnknownSaveWords(isCreating: boolean): SurfaceWords {
  const t = useTranslations("banks");
  return isCreating
    ? { title: t("form.createUnknown"), detail: t("form.createUnknownDetail") }
    : { title: t("form.saveUnknown"), detail: t("form.saveUnknownDetail") };
}

export function BankForm({ mode, initial, onStaleBank }: Readonly<BankFormProps>) {
  const t = useTranslations("banks");
  const router = useRouter();
  const [problem, setProblem] = useState<ProblemDetails | null>(null);
  // Set by a save that succeeded. The form stays busy until the next page replaces it: enabled again,
  // the button would take a second click and send the same bank twice.
  const [saved, setSaved] = useState(false);

  // Hydration marker: until React attaches the submit handler, a click on
  // the submit button performs a NATIVE GET submission that leaks the form
  // values into the URL. The attribute lets QA (and any automation) wait for
  // the wired form instead of racing it.
  const formRef = useRef<HTMLFormElement>(null);
  useEffect(() => {
    formRef.current?.setAttribute("data-hydrated", "true");
  }, []);

  const {
    register,
    handleSubmit,
    setError,
    watch,
    formState: { errors, isSubmitting },
  } = useZodForm<BankFormValues>(BankSchema, {
    defaultValues: {
      name: initial?.name ?? "",
      shortName: initial?.shortName ?? "",
    },
  });

  const fieldErrors = useBankFieldErrors(errors);
  const submitting = isSubmitting || saved;
  const nameLength = (watch("name") ?? "").length;

  const handleHttpError = (err: HttpError) => {
    if (err.problem.status !== HttpStatus.UNPROCESSABLE_ENTITY || !err.problem.violations) {
      setProblem(err.problem);
      return;
    }
    // Map server-side violations onto the same RHF errors object the
    // client validation populates, so the UI surfaces both via
    // `errors[name]?.message` without a parallel "violations" channel.
    let mappedAny = false;
    let unmappedExist = false;
    for (const violation of err.problem.violations) {
      if (isBankFieldName(violation.field)) {
        setError(violation.field, serverViolationError(violation));
        mappedAny = true;
      } else {
        unmappedExist = true;
      }
    }
    if (!mappedAny || unmappedExist) {
      setProblem(err.problem);
      return;
    }
    // Every violation landed on a field: the outcome is fully represented in
    // the form, so any previously persistent surface must not survive it.
    setProblem(null);
  };

  const onSubmit = handleSubmit(async (values) => {
    // No eager clear here: a previous error stays visible while the retry is in
    // flight and is replaced only at the outcome — an explicit clear on
    // success, a new failure through `setProblem`.
    try {
      if (mode === PersistenceAction.CREATING) {
        const useCase = container.get<CreateBank>("BackOfficeCreateBank");
        const created = await useCase.run(values);
        setProblem(null);
        setSaved(true);
        toastNotifier.success(t("form.created"), { description: created.name });
        router.push(safeHref(bankRoutes.detail(created.id)));
        router.refresh();
        return;
      }

      if (!initial) {
        throw new Error("BankForm in edit mode requires `initial`.");
      }

      const useCase = container.get<UpdateBank>("BackOfficeUpdateBank");
      const updated = await useCase.run(initial.id, values);
      setProblem(null);
      setSaved(true);
      toastNotifier.success(t("form.saved"), { description: updated.name });
      router.push(safeHref(bankRoutes.detail(updated.id)));
      router.refresh();
    } catch (err) {
      if (!(err instanceof HttpError)) throw err;
      handleHttpError(err);
    }
  });

  const cancelHref = safeHref(
    mode === PersistenceAction.UPDATING && initial
      ? bankRoutes.detail(initial.id)
      : bankRoutes.list,
  );

  const isCreating = mode === PersistenceAction.CREATING;
  const unknownSaveWords = useUnknownSaveWords(isCreating);
  const submitLabelIdle = isCreating ? t("form.create") : t("form.save");

  // Typed recovery lives here (bank-specific component): a stale 404 on an edit
  // heals by re-running the page load via `onStaleBank`. Create mode never
  // offers a recovery action, whatever the problem type.
  const recoveryAction =
    !isCreating && problem?.type === BankProblemType.NOT_FOUND && onStaleBank ? (
      <Button
        type="button"
        variant="outline"
        size="sm"
        onClick={onStaleBank}
        aria-label={t("actions.refresh")}
        title={t("actions.refreshHint")}
        data-testid="bank-form__mutation-error-refresh"
      >
        {t("actions.refresh")}
      </Button>
    ) : undefined;

  return (
    <form
      ref={formRef}
      onSubmit={onSubmit}
      className="bank-form border-border bg-card space-y-4 rounded-lg border p-4"
      data-testid="bank-form"
      noValidate
    >
      {problem ? (
        <MutationError
          problem={problem}
          words={unknownOutcomeWords(problem, unknownSaveWords)}
          onDismiss={() => setProblem(null)}
          action={recoveryAction}
          testId="bank-form__mutation-error"
        />
      ) : null}

      <FormField
        name="name"
        label={t("fields.name")}
        required
        error={fieldErrors.name}
        helper={t("form.nameHelper")}
      >
        <SingleLineTextarea
          {...register("name")}
          autoComplete="off"
          // Dedicated create route: the form is the whole page, so the first field is where the
          // user was already going. The route names itself through `metadata`, which is what
          // keeps the surface from being anonymous — but that naming does not precede the
          // focus, and the claim that it does would be wrong: `autoFocus` lands in the commit
          // phase while Next's route announcer is a passive effect, and on a direct load the
          // announcer stays silent by design. Edit mode is excluded: there the record loads
          // async, and taking the focus on arrival would be a real context change.
          // eslint-disable-next-line jsx-a11y/no-autofocus
          autoFocus={mode === PersistenceAction.CREATING}
          data-testid="bank-form__name"
        />
      </FormField>
      {nameLength >= NAME_COUNTER_THRESHOLD ? (
        <p
          className="bank-form__name-counter text-muted-foreground -mt-3 text-right text-xs tabular-nums"
          data-testid="bank-form__name-counter"
        >
          {nameLength}/{BANK_NAME_MAX_LENGTH}
        </p>
      ) : null}

      <FormField
        name="shortName"
        label={t("fields.code")}
        required
        error={fieldErrors.shortName}
        helper={t("form.codeHelper")}
      >
        <Input
          {...register("shortName")}
          autoComplete="off"
          style={{ textTransform: "uppercase" }}
          data-testid="bank-form__short-name"
        />
      </FormField>

      <footer className="bank-form__footer flex flex-col-reverse items-stretch gap-2 pt-2 sm:flex-row sm:items-center sm:justify-end">
        <Link
          href={cancelHref}
          aria-disabled={submitting || undefined}
          aria-label={isCreating ? t("form.cancelNew") : t("form.cancelEdit")}
          title={isCreating ? t("form.cancelNew") : t("form.cancelEdit")}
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
          data-testid="bank-form__submit"
        >
          {submitting ? (
            <>
              <Spinner className="size-3.5" testId="bank-form__submit-spinner" />
              {t("form.saving")}
            </>
          ) : (
            submitLabelIdle
          )}
        </Button>
      </footer>
    </form>
  );
}
