"use client";

import { useTranslations } from "next-intl";
import Link from "next/link";
import { useParams } from "next/navigation";
import { ChevronLeft, RefreshCw } from "lucide-react";
import { CorrelationIdChip, EmptyState, ProblemDisplay } from "@/components/erpify";
import { Button } from "@/components/ui/button";
import { buttonVariants } from "@/components/ui/button-variants";
import { cn } from "@/components/cn";
import { PersistenceAction, ViewStatus } from "@/context/shared/view-state/domain/ViewState";
import { BankAccountForm } from "../../../banks/[id]/accounts/_components/BankAccountForm";
import { BankAccountStatusControl } from "../../../banks/[id]/accounts/_components/BankAccountStatusControl";
import { useBankAccountEditLoader } from "../../../banks/[id]/accounts/_components/useBankAccountEditLoader";
import { bankAccountRoutes } from "../../_lib/bankAccountRoutes";

/** Single source — the form's stale-404 Refresh focuses this CTA once not-found lands. */
const BACK_TO_LIST_TESTID = "bank-account-edit__back-to-list";

/**
 * Standalone edit for the cross-bank hub, keyed by account id alone — the
 * account owns its `bankId`, so no bank sits in the URL and there is no
 * foreign-bank guard (the nested `/banks/{id}/accounts/{id}/edit` still needs
 * one because every link there keys off the URL's bank). Cancel and a
 * successful save return to the global list, not under a bank.
 */
export default function StandaloneEditBankAccountPage() {
  const t = useTranslations("bankAccounts");
  const params = useParams<{ id: string }>();
  const accountId = params?.id ?? "";
  const { state, account, problem, setAccount, containerRef, requestRefresh, retryLoad } =
    useBankAccountEditLoader({ accountId, backToListTestId: BACK_TO_LIST_TESTID });

  return (
    <div
      ref={containerRef}
      tabIndex={-1}
      className="bank-account-edit mx-auto w-full max-w-screen-md space-y-4 outline-none sm:space-y-6"
      data-testid="bank-account-edit"
      data-state={state}
    >
      <Link
        href={bankAccountRoutes.list}
        className="text-muted-foreground hover:text-foreground inline-flex items-center gap-1 any-pointer-coarse:min-h-11 text-xs"
        aria-label={t("detail.back")}
        title={t("detail.back")}
        data-testid="bank-account-edit__back-link"
      >
        <ChevronLeft className="size-3" aria-hidden="true" />
        {t("detail.back")}
      </Link>

      {state === ViewStatus.LOADING ? (
        <p
          className="text-muted-foreground text-sm"
          role="status"
          aria-live="polite"
          data-testid="bank-account-edit__loading"
        >
          {t("detail.loading")}
        </p>
      ) : null}

      {state === ViewStatus.NOT_FOUND && problem ? (
        <div data-testid="bank-account-edit__not-found">
          <EmptyState
            variant="first-run"
            heading={t("detail.notFound")}
            description={t("detail.notFoundDescription")}
            action={
              <div className="flex flex-col items-center gap-2">
                <CorrelationIdChip id={problem["correlation-id"]} label={t("detail.errorId")} />
                <Link
                  href={bankAccountRoutes.list}
                  className={cn(buttonVariants())}
                  data-testid={BACK_TO_LIST_TESTID}
                >
                  {t("detail.back")}
                </Link>
              </div>
            }
          />
        </div>
      ) : null}

      {state === ViewStatus.ERROR && problem ? (
        <div data-testid="bank-account-edit__error">
          <ProblemDisplay
            problem={problem}
            variant="panel"
            action={
              <Button
                type="button"
                onClick={retryLoad}
                data-testid="bank-account-edit__retry"
                aria-label={t("list.retry")}
                title={t("detail.retryHint")}
              >
                <RefreshCw className="size-4" aria-hidden="true" />
                {t("list.retry")}
              </Button>
            }
          />
        </div>
      ) : null}

      {state === ViewStatus.READY && account ? (
        <>
          <header
            className="bank-account-edit__header space-y-1"
            data-testid="bank-account-edit__header"
          >
            <h1
              className="text-foreground text-xl font-semibold tracking-tight sm:text-2xl"
              data-testid="bank-account-edit__title"
            >
              {t("actions.editAccount")}
            </h1>
            <p
              className="text-muted-foreground text-sm break-words"
              data-testid="bank-account-edit__subtitle"
            >
              {t("form.editSubtitle", { name: account.holderName })}
            </p>
          </header>

          <BankAccountForm
            key={account.id}
            mode={PersistenceAction.UPDATING}
            bankId={account.bankId ?? ""}
            returnTo={bankAccountRoutes.list}
            initial={{
              id: account.id,
              holderName: account.holderName,
              iban: account.iban,
              bic: account.bic,
              alias: account.alias,
              currency: account.currency,
            }}
            onStaleAccount={requestRefresh}
          />

          <BankAccountStatusControl account={account} onChanged={setAccount} />
        </>
      ) : null}
    </div>
  );
}
