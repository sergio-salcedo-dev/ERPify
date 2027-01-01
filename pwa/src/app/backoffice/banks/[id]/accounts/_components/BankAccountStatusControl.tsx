"use client";

import { useEffect, useId, useRef, useState } from "react";
import { useTranslations } from "next-intl";
import { MutationError } from "@/components/erpify";
import { useUnsavedWork } from "@/context/shared/navigation/application/useUnsavedWork";
import { container } from "@/context/shared/dependency-injection/infrastructure/Container";
import { ChangeBankAccountStatus } from "@/context/backoffice/bankaccount/application/ChangeBankAccountStatus";
import { BANK_ACCOUNT_STATUSES } from "@/context/backoffice/bankaccount/application/schemas/BankAccountSchema";
import type {
  BankAccount,
  BankAccountStatus,
} from "@/context/backoffice/bankaccount/domain/BankAccount";
import { isOutcomeUnknown } from "@/context/shared/http-client/domain/isOutcomeUnknown";
import { HttpError } from "@/context/shared/http-client/domain/HttpError";
import { toastNotifier } from "@/context/shared/notification/infrastructure/Toast";
import { useBankAccountStatusLabels } from "../../../../bank-accounts/_lib/useBankAccountStatusLabels";
import type { ProblemDetails } from "@/context/shared/error/domain/ProblemDetails";

const SELECT_CLASS =
  "border-border bg-background text-foreground focus-visible:ring-ring h-9 any-pointer-coarse:h-11 w-full rounded-md border px-2 text-sm focus-visible:ring-2 focus-visible:outline-none sm:w-56";

interface BankAccountStatusControlProps {
  account: BankAccount;
  /** Hands the freshly transitioned account back so the page reflects the new status in place. */
  onChanged: (account: BankAccount) => void;
}

/**
 * Lifecycle status transition, deliberately separate from the descriptive edit form: status is a
 * distinct intent that hits its own `PATCH /bank-accounts/{id}/status` endpoint. A failure surfaces in
 * the persistent {@link MutationError}; a redundant transition is a server-side no-op.
 */
export function BankAccountStatusControl({
  account,
  onChanged,
}: Readonly<BankAccountStatusControlProps>) {
  const t = useTranslations("bankAccounts");
  const statusLabels = useBankAccountStatusLabels();
  const [selected, setSelected] = useState<BankAccountStatus>(account.status);
  const [problem, setProblem] = useState<ProblemDetails | null>(null);
  const [saving, setSaving] = useState(false);
  const inFlight = useRef(false);
  const selectRef = useRef<HTMLSelectElement>(null);
  const saveRef = useRef<HTMLButtonElement>(null);
  const heldFocus = useRef(false);
  const noteId = useId();
  const isDirty = selected !== account.status;
  useUnsavedWork(isDirty);
  const outcomeUnknown = problem !== null && isOutcomeUnknown(problem);
  // While it is being saved, or may have been, nobody can say that the chosen status is not saved.
  const isKnownUnsaved = isDirty && !saving && !outcomeUnknown;

  // Re-seed the pending selection whenever the account prop arrives with a different status from
  // another source (a refetch, a realtime update): the dropdown and `isDirty` track the
  // authoritative status instead of silently desyncing. Adjusting state during render is the
  // React-sanctioned reset, not an effect. A save in flight defers the re-seed (the control is
  // disabled then), so a disabled dropdown never jumps mid-save; it syncs once `saving` clears.
  const [syncedStatus, setSyncedStatus] = useState<BankAccountStatus>(account.status);
  if (account.status !== syncedStatus && !saving) {
    setSyncedStatus(account.status);
    setSelected(account.status);
  }

  // The button is disabled while it saves and has nothing to save after it, and both drop the focus it had. A
  // failure needs none of this, because its message takes the focus.
  useEffect(() => {
    if (saving || !heldFocus.current) return;
    heldFocus.current = false;
    const { activeElement, body } = globalThis.document;
    if (activeElement === null || activeElement === body || activeElement === saveRef.current) {
      selectRef.current?.focus({ preventScroll: true });
    }
  }, [saving]);

  const onSubmit = async (): Promise<void> => {
    if (inFlight.current) return;
    inFlight.current = true;
    heldFocus.current = globalThis.document.activeElement === saveRef.current;
    setSaving(true);
    try {
      const useCase = container.get<ChangeBankAccountStatus>("BackOfficeChangeBankAccountStatus");
      const updated = await useCase.run(account.id, selected);
      setProblem(null);
      toastNotifier.success(t("lifecycle.changed"), { description: statusLabels[updated.status] });
      onChanged(updated);
    } catch (err) {
      if (!(err instanceof HttpError)) throw err;
      setProblem(err.problem);
    } finally {
      inFlight.current = false;
      setSaving(false);
    }
  };

  return (
    <section
      className="bank-account-status border-border space-y-3 rounded-md border p-4"
      data-testid="bank-account-status"
    >
      <div className="space-y-1">
        <h2 className="text-foreground text-base font-semibold">{t("fields.status")}</h2>
        <p className="text-muted-foreground text-sm">{t("lifecycle.description")}</p>
      </div>

      {problem ? (
        <MutationError
          problem={problem}
          words={
            outcomeUnknown
              ? { title: t("lifecycle.unknown"), detail: t("lifecycle.unknownDetail") }
              : undefined
          }
          onDismiss={() => setProblem(null)}
          testId="bank-account-status__error"
        />
      ) : null}

      <div className="flex flex-col gap-2 sm:flex-row sm:items-center">
        <label htmlFor="bank-account-status__select" className="sr-only">
          {t("lifecycle.label")}
        </label>
        <select
          ref={selectRef}
          id="bank-account-status__select"
          className={SELECT_CLASS}
          value={selected}
          onChange={(event) => setSelected(event.target.value as BankAccountStatus)}
          disabled={saving}
          aria-describedby={isKnownUnsaved ? noteId : undefined}
          data-testid="bank-account-status__select"
        >
          {BANK_ACCOUNT_STATUSES.map((status) => (
            <option key={status} value={status}>
              {statusLabels[status]}
            </option>
          ))}
        </select>
        <button
          ref={saveRef}
          type="button"
          className="bg-primary text-primary-foreground hover:bg-primary/90 inline-flex h-9 any-pointer-coarse:h-11 items-center justify-center rounded-md px-4 text-sm font-medium disabled:pointer-events-none disabled:opacity-50"
          disabled={saving || (!isDirty && !outcomeUnknown)}
          onClick={() => void onSubmit()}
          title={t("lifecycle.changeNamed", { name: account.holderName })}
          aria-label={t("lifecycle.change")}
          data-testid="bank-account-status__save"
        >
          {saving ? t("form.saving") : t("lifecycle.change")}
        </button>
      </div>
      {isKnownUnsaved ? (
        <p
          id={noteId}
          className="text-muted-foreground text-xs"
          data-testid="bank-account-status__unsaved"
        >
          {t("lifecycle.unsaved")}
        </p>
      ) : null}
    </section>
  );
}
