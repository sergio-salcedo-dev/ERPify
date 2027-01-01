"use client";

import { useCallback, useEffect, useRef, useState, type ReactNode } from "react";
import { useTranslations } from "next-intl";
import Link from "next/link";
import { useParams, useRouter } from "next/navigation";
import { ChevronLeft, Clock, Landmark, Pencil, RefreshCw, Trash2 } from "lucide-react";
import { container } from "@/context/shared/dependency-injection/infrastructure/Container";
import { FindBankAccount } from "@/context/backoffice/bankaccount/application/FindBankAccount";
import { DeleteBankAccount } from "@/context/backoffice/bankaccount/application/DeleteBankAccount";
import type { BankAccount } from "@/context/backoffice/bankaccount/domain/BankAccount";
import { BankAccountProblemType } from "@/context/backoffice/bankaccount/domain/BankAccountProblemType";
import {
  bankAccountTopics,
  useBankAccountRealtime,
  type BankAccountTopic,
} from "@/context/backoffice/bankaccount/infrastructure/bankAccountRealtime";
import { useCan } from "@/context/shared/access/application/useCan";
import { Permission } from "@/context/shared/access/domain/Permission";
import { HttpStatus } from "@/context/shared/http-client/domain/HttpStatus";
import type { ProblemDetails } from "@/context/shared/error/domain/ProblemDetails";
import { problemOf } from "@/context/shared/error/infrastructure/problemOf";
import {
  CopyButton,
  CorrelationIdChip,
  DeleteResourceButton,
  EmptyState,
  MutationError,
  useUnknownDeleteWords,
  ProblemDisplay,
  SLOT,
  SlottedMessage,
  StatusBadge,
} from "@/components/erpify";
import { Button } from "@/components/ui/button";
import { buttonVariants } from "@/components/ui/button-variants";
import { cn } from "@/components/cn";
import { isUuid } from "@/context/shared/uuid/infrastructure/isUuid";
import { useDateTimeProvider } from "@/context/shared/date-time-provider/infrastructure/useDateTimeProvider";
import { useFocusFallback } from "@/context/shared/keyboard/application/useFocusFallback";
import { safeHref } from "@/context/shared/navigation/domain/safeHref";
import { toastNotifier } from "@/context/shared/notification/infrastructure/Toast";
import { ViewStatus } from "@/context/shared/view-state/domain/ViewState";
import { bankRoutes } from "../../banks/_lib/bankRoutes";
import { bankAccountRoutes } from "../_lib/bankAccountRoutes";
import { BANK_ACCOUNT_STATUS_VARIANT } from "../_lib/bankAccountStatus";
import { useBankAccountStatusLabels } from "../_lib/useBankAccountStatusLabels";
import { useDeleteRefusalWords } from "./_lib/useDeleteRefusalWords";
import { IbanCell } from "../../banks/[id]/accounts/_components/IbanCell";
import { BankAccountEvidenceSection } from "./_components/BankAccountEvidenceSection";
import { AuditResourceType } from "@/context/backoffice/audit/domain/AuditedRecord";
import { RecordHistory } from "@/context/backoffice/audit/infrastructure/ui/RecordHistory";

type State = ViewStatus;

/** Single source — the stale-delete Refresh focuses this CTA once the not-found state lands. */
const BACK_TO_LIST_TESTID = "bank-accounts-detail__back-to-list";

// Validate the route id as a UUID before it flows into the realtime detail topic
// (defense in depth): a malformed id never opens a junk subscription, and
// the detail fetch already rejects it with a 400/404. Subscribing to
// `bankAccountTopics.detail(id)` is what WIRES the per-account topic end-to-end.
function detailTopics(id: string): BankAccountTopic[] {
  return id && isUuid(id) ? [bankAccountTopics.detail(id)] : [];
}

export default function BankAccountDetailPage() {
  const t = useTranslations("bankAccounts");
  const params = useParams<{ id: string }>();
  const router = useRouter();
  // The API writes ids in lower case, and every event is matched against this one.
  const id = (params?.id ?? "").toLowerCase();
  const [state, setState] = useState<State>(ViewStatus.LOADING);
  const [account, setAccount] = useState<BankAccount | null>(null);
  const [problem, setProblem] = useState<ProblemDetails | null>(null);
  const [revealed, setRevealed] = useState(false);
  const containerRef = useRef<HTMLDivElement>(null);
  // Set once a remote delete lands: suppress the detail UI (so the now-deleted id
  // never refetches into a "not found" flash) while we redirect to the list.
  const [redirecting, setRedirecting] = useState(false);
  // The same fact for the handlers, which a render has not reached yet: one deletion can be learnt twice,
  // from the answer to the reader's own request and from the event it raises, and is told once.
  const redirectingRef = useRef(false);

  // Every load takes the next number, and only the latest may write: a retry and a realtime refresh can
  // overlap, and the older answer may arrive last. Leaving the account takes one too.
  const loadSequenceRef = useRef(0);
  // True while the reader waits for a load they can see.
  const awaitedRef = useRef(false);
  const focusFallback = useFocusFallback(containerRef);

  // Reset state when the id changes to avoid a synchronous setState in an effect.
  const [prevId, setPrevId] = useState(id);
  if (id !== prevId) {
    setPrevId(id);
    setState(ViewStatus.LOADING);
    setAccount(null);
    setProblem(null);
    setRevealed(false);
  }

  // Suppress the detail UI and navigate to the list. Shared by the realtime
  // remote-delete path and the user-initiated delete so the gone id never
  // refetches into a "not found" flash while the redirect is in flight.
  function redirectToList(): void {
    redirectingRef.current = true;
    setRedirecting(true);
    router.push(bankAccountRoutes.list);
  }

  function handleDeleted(): void {
    if (redirectingRef.current) return;
    toastNotifier.success(
      t("list.deleted"),
      account ? { description: account.holderName } : undefined,
    );
    redirectToList();
  }

  function handleDeletedElsewhere(): void {
    if (redirectingRef.current) return;
    toastNotifier.info(
      t("list.deleted"),
      account
        ? { description: t("detail.deletedElsewhere", { name: account.holderName }) }
        : undefined,
    );
    redirectToList();
  }

  // Loads the account by id. `silent` skips the LOADING flash and keeps the current account on a transient
  // failure: a realtime refresh nobody asked for.
  const loadAccount = useCallback(
    async (options?: { silent?: boolean }): Promise<void> => {
      if (!id || redirectingRef.current) return;
      loadSequenceRef.current += 1;
      const sequence = loadSequenceRef.current;
      const isStale = (): boolean => sequence !== loadSequenceRef.current || redirectingRef.current;
      if (!options?.silent) awaitedRef.current = true;
      try {
        const result = await container.get<FindBankAccount>("BackOfficeFindBankAccount").run(id);
        if (isStale()) return;
        setAccount(result);
        setState(ViewStatus.READY);
      } catch (err) {
        if (isStale()) return;
        const failed = problemOf(err);
        // A refresh that took the place of a load the reader is waiting for owes them its outcome.
        if (awaitedRef.current) {
          setState(
            failed.status === HttpStatus.NOT_FOUND ? ViewStatus.NOT_FOUND : ViewStatus.ERROR,
          );
        } else if (failed.type === BankAccountProblemType.NOT_FOUND) {
          // A record that no longer exists must not stay on screen as if it did. Only the API's own answer
          // says so: a proxy answers 404 too while the API restarts.
          focusFallback.hold();
          setState(ViewStatus.NOT_FOUND);
        } else {
          return;
        }
        setProblem(failed);
      }
      awaitedRef.current = false;
    },
    [id, focusFallback],
  );

  // Real-time sync from OTHER clients over the per-account detail topic:
  // the broadcast is PII-free, so an `updated` event REFETCHES rather than reading
  // account data off the payload; a `deleted` event redirects to the list so the
  // gone id never refetches into a "not found" flash; a reconnect reconciles by a
  // silent refetch (Mercure has no replay).
  useBankAccountRealtime(detailTopics(id), {
    onUpdated: (event) => {
      if (event.id === id) {
        loadAccount({ silent: true });
      }
    },
    onDeleted: (event) => {
      if (event.id === id) {
        handleDeletedElsewhere();
      }
    },
    onReconnect: () => {
      loadAccount({ silent: true });
    },
  });

  useEffect(() => {
    const sequence = loadSequenceRef;
    // Fire-and-forget: loadAccount handles its own errors, so the floating
    // promise is intentional.
    // eslint-disable-next-line react-hooks/set-state-in-effect
    loadAccount();
    return () => {
      sequence.current += 1;
    };
  }, [loadAccount]);

  function retryLoad(): void {
    // The button that asked leaves with the error, so the focus moves to the page first.
    containerRef.current?.focus();
    setState(ViewStatus.LOADING);
    // Fire-and-forget: loadAccount handles its own errors.
    void loadAccount();
  }

  return (
    <div
      ref={containerRef}
      tabIndex={-1}
      className="bank-accounts-detail mx-auto w-full max-w-screen-2xl space-y-4 outline-none sm:space-y-6 2xl:max-w-[120rem]"
      data-testid="bank-accounts-detail"
      data-state={state}
    >
      <BackLink />

      {redirecting ? (
        <p
          className="text-muted-foreground text-sm"
          role="status"
          aria-live="polite"
          data-testid="bank-accounts-detail__redirecting"
        >
          {t("detail.redirecting")}
        </p>
      ) : null}

      {!redirecting && state === ViewStatus.LOADING ? (
        <p
          className="text-muted-foreground text-sm"
          role="status"
          aria-live="polite"
          data-testid="bank-accounts-detail__loading"
        >
          {t("detail.loading")}
        </p>
      ) : null}

      {!redirecting && state === ViewStatus.NOT_FOUND && problem ? (
        <div data-testid="bank-accounts-detail__not-found">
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

      {!redirecting && state === ViewStatus.ERROR && problem ? (
        <div data-testid="bank-accounts-detail__error">
          <ProblemDisplay
            problem={problem}
            variant="panel"
            action={
              <Button
                type="button"
                onClick={retryLoad}
                data-testid="bank-accounts-detail__retry"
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

      {!redirecting && state === ViewStatus.READY && account ? (
        <BankAccountDetailReady
          account={account}
          revealed={revealed}
          onReveal={() => setRevealed(true)}
          onHide={() => setRevealed(false)}
          onDeleted={handleDeleted}
          onRefresh={retryLoad}
        />
      ) : null}
    </div>
  );
}

function BankAccountDetailReady({
  account,
  revealed,
  onReveal,
  onHide,
  onDeleted,
  onRefresh,
}: Readonly<{
  account: BankAccount;
  revealed: boolean;
  onReveal: () => void;
  onHide: () => void;
  /** Runs after a successful delete — the owner says so, suppresses the UI and redirects. */
  onDeleted: () => void;
  /** Loads the account again in full view, which drops the error that asked for it. */
  onRefresh: () => void;
}>) {
  const t = useTranslations("bankAccounts");
  const statusLabels = useBankAccountStatusLabels();
  const dates = useDateTimeProvider();
  // Only the "View bank" meta link needs the owning bank; a partial payload
  // (no bankId) simply hides that link. Edit/Delete key off the account id.
  const bankId = account.bankId;
  const [deleteProblem, setDeleteProblem] = useState<ProblemDetails | null>(null);
  const isClosed = account.status === "CLOSED";
  const canReadEvidence = useCan(Permission.BANK_ACCOUNT_READ_EVIDENCE);
  // Attaching files the original through Documents first, so it needs both permissions.
  const mayAttachEvidence = useCan(Permission.BANK_ACCOUNT_ATTACH_EVIDENCE);
  const mayFileDocuments = useCan(Permission.DOCUMENT_WRITE);
  const canAttachEvidence = mayAttachEvidence && mayFileDocuments;
  const canDownloadEvidence = useCan(Permission.DOCUMENT_DOWNLOAD);
  const canEraseDocuments = useCan(Permission.DOCUMENT_ERASE);
  const deleteRefusalWords = useDeleteRefusalWords(deleteProblem);
  const unknownDeleteWords = useUnknownDeleteWords(deleteProblem, { noun: t("noun.one") });

  return (
    <>
      <header
        className="bank-accounts-detail__header flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between"
        data-testid="bank-accounts-detail__header"
      >
        <div className="min-w-0">
          <h1
            className="text-foreground min-w-0 text-xl font-semibold tracking-tight break-words sm:text-2xl"
            data-testid="bank-accounts-detail__holder"
          >
            {account.holderName}
          </h1>
          <div className="mt-1 flex min-w-0 items-center gap-2">
            <StatusBadge
              variant={BANK_ACCOUNT_STATUS_VARIANT[account.status]}
              label={statusLabels[account.status]}
              testId="bank-accounts-detail__status"
            />
          </div>
        </div>
        <div className="flex flex-wrap items-center gap-2 sm:flex-nowrap">
          <Link
            href={safeHref(bankAccountRoutes.edit(account.id))}
            className={cn(buttonVariants({ variant: "outline", size: "sm" }))}
            data-icon="inline-start"
            data-testid="bank-accounts-detail__edit-button"
            aria-label={t("actions.editNamed", { name: account.holderName })}
            title={t("actions.editNamed", { name: account.holderName })}
          >
            <Pencil className="size-3.5" aria-hidden="true" />
            {t("actions.edit")}
          </Link>
          <DeleteResourceButton
            id={account.id}
            resourceLabel={account.holderName}
            entityNoun={t("noun.one")}
            testIdPrefix="bank-accounts-detail"
            trigger={
              <Button
                variant="outline"
                size="sm"
                data-icon="inline-start"
                className="text-destructive hover:text-destructive"
                data-testid="bank-accounts-detail__delete-button"
                aria-label={t("actions.deleteNamed", { name: account.holderName })}
                title={t("actions.deleteNamed", { name: account.holderName })}
              >
                <Trash2 className="size-3.5" aria-hidden="true" />
                {t("actions.delete")}
              </Button>
            }
            onConfirmDelete={(accountId) =>
              container.get<DeleteBankAccount>("BackOfficeDeleteBankAccount").run(accountId)
            }
            onSuccess={onDeleted}
            onError={setDeleteProblem}
            guard={{
              active: !isClosed,
              title: t("guard.title"),
              description: (
                <SlottedMessage message={t("guard.description", { name: SLOT })}>
                  <span className="font-semibold">{account.holderName}</span>
                </SlottedMessage>
              ),
              action: (
                <Link
                  href={safeHref(bankAccountRoutes.edit(account.id))}
                  className={cn(buttonVariants({ size: "sm" }))}
                  data-icon="inline-start"
                  data-testid="bank-accounts-detail__delete-guard-edit"
                  aria-label={t("actions.editAccount")}
                  title={t("actions.editNamed", { name: account.holderName })}
                >
                  {t("actions.editAccount")}
                </Link>
              ),
            }}
          />
        </div>
      </header>

      {deleteProblem ? (
        <MutationError
          problem={deleteProblem}
          words={unknownDeleteWords ?? deleteRefusalWords}
          action={
            unknownDeleteWords ? (
              <Button
                type="button"
                variant="outline"
                size="sm"
                onClick={onRefresh}
                aria-label={t("actions.refresh")}
                title={t("actions.refreshHint")}
                data-testid="bank-accounts-detail__delete-error-refresh"
              >
                {t("actions.refresh")}
              </Button>
            ) : undefined
          }
          onDismiss={() => setDeleteProblem(null)}
          testId="bank-accounts-detail__delete-error"
        />
      ) : null}

      <dl
        className="bank-accounts-detail__meta border-border bg-card grid grid-cols-1 gap-4 rounded-lg border p-4 sm:grid-cols-2"
        data-testid="bank-accounts-detail__meta"
      >
        <Field
          label={t("fields.holder")}
          value={account.holderName}
          testId="bank-accounts-detail__field-holder"
        />
        <div className="bank-accounts-detail__field">
          <dt className="text-muted-foreground text-xs font-medium tracking-wide uppercase">
            {t("fields.iban")}
          </dt>
          <dd className="mt-1">
            <IbanCell
              iban={account.iban}
              revealed={revealed}
              onReveal={onReveal}
              onHide={onHide}
              testId="bank-accounts-detail__iban"
            />
          </dd>
        </div>
        <Field
          label={t("fields.bic")}
          value={account.bic ?? "—"}
          valueClassName="font-mono text-xs uppercase"
          testId="bank-accounts-detail__field-bic"
        />
        <Field
          label={t("fields.alias")}
          value={account.alias ?? "—"}
          testId="bank-accounts-detail__field-alias"
        />
        <Field
          label={t("fields.currency")}
          value={account.currency}
          valueClassName="font-mono"
          testId="bank-accounts-detail__field-currency"
        />
        {bankId ? (
          <div className="bank-accounts-detail__field">
            <dt className="text-muted-foreground flex items-center gap-1.5 text-xs font-medium tracking-wide uppercase">
              <Landmark className="size-3.5" aria-hidden="true" />
              {t("fields.bank")}
            </dt>
            <dd className="mt-1 text-sm">
              <Link
                href={safeHref(bankRoutes.detail(bankId))}
                className="text-[var(--erpify-brand)] hover:underline inline-flex items-center any-pointer-coarse:min-h-11"
                data-testid="bank-accounts-detail__bank-link"
              >
                {t("detail.viewBank")}
              </Link>
            </dd>
          </div>
        ) : null}
        {account.createdAt ? (
          <Field
            label={t("fields.created")}
            value={dates.formatIsoToRelative(account.createdAt)}
            valueTitle={dates.formatIsoToLocalDateTime(account.createdAt)}
            icon={<Clock className="size-3.5" aria-hidden="true" />}
            testId="bank-accounts-detail__field-created"
          />
        ) : null}
        {account.updatedAt ? (
          <Field
            label={t("fields.updated")}
            value={dates.formatIsoToRelative(account.updatedAt)}
            valueTitle={dates.formatIsoToLocalDateTime(account.updatedAt)}
            icon={<RefreshCw className="size-3.5" aria-hidden="true" />}
            testId="bank-accounts-detail__field-updated"
          />
        ) : null}
        <div className="bank-accounts-detail__field sm:col-span-2">
          <dt className="text-muted-foreground text-xs font-medium tracking-wide uppercase">
            {t("fields.identifier")}
          </dt>
          <dd className="mt-1 flex items-center gap-2">
            <span
              className="bank-accounts-detail__id text-foreground min-w-0 truncate font-mono text-xs"
              data-testid="bank-accounts-detail__id"
            >
              {account.id}
            </span>
            <CopyButton
              value={account.id}
              iconOnly
              size="icon-sm"
              label={t("copyId.label")}
              copiedLabel={t("copyId.copied")}
              errorLabel={t("copyId.failed")}
              title={t("copyId.detail", { id: account.id })}
              testId="bank-accounts-detail__id-copy"
            />
          </dd>
        </div>
      </dl>

      {canReadEvidence ? (
        <BankAccountEvidenceSection
          // Keyed by account: moving from one account to another remounts the section, so no list,
          // failure or in-flight upload of the previous account survives into the next.
          key={account.id}
          accountId={account.id}
          canAttach={canAttachEvidence}
          canErase={canEraseDocuments}
          canDownload={canDownloadEvidence}
        />
      ) : null}

      <RecordHistory
        resourceType={AuditResourceType.BankAccount}
        resourceId={account.id}
        revision={account.updatedAt}
        testIdPrefix="bank-accounts-detail-history"
      />
    </>
  );
}

function BackLink() {
  const t = useTranslations("bankAccounts");
  return (
    <Link
      href={bankAccountRoutes.list}
      className="text-muted-foreground hover:text-foreground inline-flex items-center gap-1 any-pointer-coarse:min-h-11 text-xs"
      aria-label={t("detail.back")}
      title={t("detail.back")}
      data-testid="bank-accounts-detail__back-link"
    >
      <ChevronLeft className="size-3" aria-hidden="true" />
      {t("detail.back")}
    </Link>
  );
}

function Field({
  label,
  value,
  valueClassName,
  valueTitle,
  icon,
  testId,
}: Readonly<{
  label: string;
  value: string;
  valueClassName?: string;
  valueTitle?: string;
  icon?: ReactNode;
  testId?: string;
}>) {
  return (
    <div className="bank-accounts-detail__field">
      <dt className="text-muted-foreground flex items-center gap-1.5 text-xs font-medium tracking-wide uppercase">
        {icon}
        {label}
      </dt>
      <dd
        className={cn("text-foreground mt-1 text-sm break-words", valueClassName)}
        title={valueTitle}
        data-testid={testId}
      >
        {value}
      </dd>
    </div>
  );
}
