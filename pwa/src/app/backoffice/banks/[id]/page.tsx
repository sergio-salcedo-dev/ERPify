"use client";

import { useCallback, useEffect, useRef, useState, type ReactNode } from "react";
import { useTranslations } from "next-intl";
import Link from "next/link";
import { useParams, useRouter } from "next/navigation";
import { ChevronLeft, Clock, Pencil, RefreshCw } from "lucide-react";
import { container } from "@/context/shared/dependency-injection/infrastructure/Container";
import { FindBank } from "@/context/backoffice/bank/application/FindBank";
import type { Bank } from "@/context/backoffice/bank/domain/Bank";
import { BankProblemType } from "@/context/backoffice/bank/domain/BankProblemType";
import { isOutcomeUnknown } from "@/context/shared/http-client/domain/isOutcomeUnknown";
import type { ProblemDetails } from "@/context/shared/error/domain/ProblemDetails";
import { problemOf } from "@/context/shared/error/infrastructure/problemOf";
import {
  CopyButton,
  CorrelationIdChip,
  EmptyState,
  ImageDisplay,
  MutationError,
  useUnknownDeleteWords,
  ProblemDisplay,
  StatusBadge,
} from "@/components/erpify";
import { Button } from "@/components/ui/button";
import { buttonVariants } from "@/components/ui/button-variants";
import { cn } from "@/components/cn";
import { isUuid } from "@/context/shared/uuid/infrastructure/isUuid";
import { useDateTimeProvider } from "@/context/shared/date-time-provider/infrastructure/useDateTimeProvider";
import { useNumberFormatter } from "@/context/shared/number-formatter/infrastructure/useNumberFormatter";
import { isRecentlyCreated } from "../_lib/bankRecency";
import { useFocusFallback } from "@/context/shared/keyboard/application/useFocusFallback";
import { safeHref } from "@/context/shared/navigation/domain/safeHref";
import { toastNotifier } from "@/context/shared/notification/infrastructure/Toast";
import { ViewStatus } from "@/context/shared/view-state/domain/ViewState";
import { HttpStatus } from "@/context/shared/http-client/domain/HttpStatus";
import { bankRoutes } from "../_lib/bankRoutes";
import { DeleteBankButton } from "../_components/DeleteBankButton";
import {
  bankTopics,
  useBankRealtime,
  type BankTopic,
} from "@/context/backoffice/bank/infrastructure/bankRealtime";
import { AuditResourceType } from "@/context/backoffice/audit/domain/AuditedRecord";
import { RecordHistory } from "@/context/backoffice/audit/infrastructure/ui/RecordHistory";

type State = ViewStatus;

/** Single source — the stale-delete Refresh focuses this CTA once the not-found state lands. */
const BACK_TO_LIST_TESTID = "banks-detail__back-to-list";

// Validate the route id as a UUID before it flows into the realtime topic
// (defense in depth): a malformed id never opens a junk subscription, and the
// detail fetch already rejects it with a 400/404.
function detailTopics(id: string): BankTopic[] {
  return id && isUuid(id) ? [bankTopics.detail(id)] : [];
}

export default function BankDetailPage() {
  const t = useTranslations("banks");
  const params = useParams<{ id: string }>();
  const router = useRouter();
  // The API writes ids in lower case, and every event is matched against this one.
  const id = (params?.id ?? "").toLowerCase();
  const [state, setState] = useState<State>(ViewStatus.LOADING);
  const [bank, setBank] = useState<Bank | null>(null);
  const [problem, setProblem] = useState<ProblemDetails | null>(null);
  // Persistent error of the delete mutation (the dialog closes itself on
  // failure; the problem lands here, under the H1).
  const [deleteProblem, setDeleteProblem] = useState<ProblemDetails | null>(null);
  // Armed by the error surface's Refresh: once the re-fetch settles, focus
  // the not-found CTA (the expected landing) or fall back to the page
  // container — dismissing the surface must never strand focus on <body>.
  const containerRef = useRef<HTMLDivElement>(null);
  const pendingRefreshFocusRef = useRef(false);
  // Every load takes the next number, and only the latest may write: a retry and a realtime refresh can
  // overlap, and the older answer may arrive last. Leaving the bank takes one too.
  const loadSequenceRef = useRef(0);
  // True while the reader waits for a load they can see.
  const awaitedRef = useRef(false);
  const focusFallback = useFocusFallback(containerRef);
  // Set once a delete succeeds: suppress the detail UI (so the now-deleted id
  // never refetches into a "Bank not found" flash) while we redirect cleanly
  // to the list, where the success toast lands.
  const [redirecting, setRedirecting] = useState(false);
  // The same fact for the handlers, which a render has not reached yet: one deletion can be learnt twice,
  // from the answer to the reader's own request and from the event it raises, and is told once.
  const redirectingRef = useRef(false);

  // Reset state when ID changes to avoid synchronous setState in useEffect
  const [prevId, setPrevId] = useState(id);
  if (id !== prevId) {
    setPrevId(id);
    setState(ViewStatus.LOADING);
    setBank(null);
    setProblem(null);
    setDeleteProblem(null);
  }

  function redirectToList(): void {
    redirectingRef.current = true;
    setRedirecting(true);
    setDeleteProblem(null);
    router.push(bankRoutes.list);
  }

  function handleDeleted(): void {
    if (redirectingRef.current) return;
    toastNotifier.success(t("list.deleted"), bank ? { description: bank.name } : undefined);
    redirectToList();
  }

  function handleDeletedElsewhere(): void {
    if (redirectingRef.current) return;
    toastNotifier.info(
      t("list.deleted"),
      bank ? { description: t("detail.deletedElsewhere", { name: bank.name }) } : undefined,
    );
    redirectToList();
  }

  // Loads the bank by id. `silent` skips the LOADING flash and keeps the current bank on a transient
  // failure: a realtime refresh nobody asked for.
  const loadBank = useCallback(
    async (options?: { silent?: boolean }): Promise<void> => {
      if (!id || redirectingRef.current) return;
      loadSequenceRef.current += 1;
      const sequence = loadSequenceRef.current;
      const isStale = (): boolean => sequence !== loadSequenceRef.current || redirectingRef.current;
      if (!options?.silent) awaitedRef.current = true;
      try {
        const result = await container.get<FindBank>("BackOfficeFindBank").run(id);
        if (isStale()) return;
        setBank(result);
        setState(ViewStatus.READY);
      } catch (err) {
        if (isStale()) return;
        const failed = problemOf(err);
        // A refresh that took the place of a load the reader is waiting for owes them its outcome.
        if (awaitedRef.current) {
          setState(
            failed.status === HttpStatus.NOT_FOUND ? ViewStatus.NOT_FOUND : ViewStatus.ERROR,
          );
        } else if (failed.type === BankProblemType.NOT_FOUND) {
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

  // Real-time sync from OTHER clients (Mercure): reflect remote edits live, and
  // on a remote delete fall through to the same redirect-to-list flow as a local
  // delete so the now-gone id never refetches into a "not found" flash.
  useBankRealtime(detailTopics(id), {
    onUpdated: (incoming) => {
      if (incoming.id === id) {
        setBank(incoming);
      }
    },
    onDeleted: (deletedId) => {
      if (deletedId === id) {
        handleDeletedElsewhere();
      }
    },
    // On stream re-open after a drop, silently re-fetch this bank to reconcile an
    // update/delete missed during the gap (Mercure has no replay). Fire-and-forget:
    // a block body keeps the callback's `void` return so the promise isn't returned.
    onReconnect: () => {
      loadBank({ silent: true });
    },
  });

  useEffect(() => {
    if (!pendingRefreshFocusRef.current || state === ViewStatus.LOADING) return;
    pendingRefreshFocusRef.current = false;
    const backToList = globalThis.document.querySelector<HTMLElement>(
      `[data-testid="${BACK_TO_LIST_TESTID}"]`,
    );
    (backToList ?? containerRef.current)?.focus();
  }, [state, bank]);

  useEffect(() => {
    // loadBank only setState()s after an `await` (or not at all on the guard
    // path), so it cannot cascade renders synchronously — the rule can't see
    // through the stable useCallback boundary. Mirrors the list page's loadBanks.
    const sequence = loadSequenceRef;
    // Fire-and-forget: loadBank handles its own errors, so the floating promise is
    // intentional.
    // eslint-disable-next-line react-hooks/set-state-in-effect
    loadBank();
    return () => {
      sequence.current += 1;
    };
  }, [loadBank]);

  function retryLoad(): void {
    // The retry button leaves with the error, so the focus moves to the page first.
    containerRef.current?.focus();
    setState(ViewStatus.LOADING);
    // Fire-and-forget: loadBank handles its own errors.
    void loadBank();
  }

  return (
    <div
      ref={containerRef}
      tabIndex={-1}
      className="banks-detail mx-auto w-full max-w-screen-2xl space-y-4 outline-none sm:space-y-6 2xl:max-w-[120rem]"
      data-testid="banks-detail"
      data-state={state}
    >
      <BackLink />

      {redirecting ? (
        <p
          className="text-muted-foreground text-sm"
          role="status"
          aria-live="polite"
          data-testid="banks-detail__redirecting"
        >
          {t("detail.redirecting")}
        </p>
      ) : null}

      {!redirecting && state === ViewStatus.LOADING ? (
        <p
          className="text-muted-foreground text-sm"
          role="status"
          aria-live="polite"
          data-testid="banks-detail__loading"
        >
          {t("detail.loading")}
        </p>
      ) : null}

      {!redirecting && state === ViewStatus.NOT_FOUND && problem ? (
        <div data-testid="banks-detail__not-found">
          <EmptyState
            variant="first-run"
            heading={t("detail.notFound")}
            description={t("detail.notFoundDescription")}
            action={
              <div className="flex flex-col items-center gap-2">
                <CorrelationIdChip id={problem["correlation-id"]} label={t("detail.errorId")} />
                <Link
                  href={bankRoutes.list}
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
        <div data-testid="banks-detail__error">
          <ProblemDisplay
            problem={problem}
            variant="panel"
            action={
              <Button
                type="button"
                onClick={retryLoad}
                data-testid="banks-detail__retry"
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

      {!redirecting && state === ViewStatus.READY && bank ? (
        <BankDetailReady
          bank={bank}
          deleteProblem={deleteProblem}
          onDeleted={handleDeleted}
          onDeleteError={setDeleteProblem}
          onDismissDeleteError={() => setDeleteProblem(null)}
          onRefresh={() => {
            // A stale 404 heals by re-fetching: the load lands on the
            // not-found empty state with "Back to banks".
            setDeleteProblem(null);
            pendingRefreshFocusRef.current = true;
            // Fire-and-forget: loadBank handles its own errors.
            loadBank();
          }}
        />
      ) : null}
    </div>
  );
}

function BankDetailReady({
  bank,
  deleteProblem,
  onDeleted,
  onDeleteError,
  onDismissDeleteError,
  onRefresh,
}: Readonly<{
  bank: Bank;
  deleteProblem: ProblemDetails | null;
  onDeleted: () => void;
  onDeleteError: (problem: ProblemDetails) => void;
  onDismissDeleteError: () => void;
  onRefresh: () => void;
}>) {
  const t = useTranslations("banks");
  const dates = useDateTimeProvider();
  const numbers = useNumberFormatter();
  return (
    <>
      <header
        className="banks-detail__header flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between"
        data-testid="banks-detail__header"
      >
        <div className="flex min-w-0 items-start gap-3">
          <ImageDisplay
            imageId={bank.logoImageId}
            alt=""
            className="size-14 rounded-lg"
            testId="banks-detail__logo"
          />
          <div className="min-w-0">
            {/* The detail page is the canonical home of the full value:
                the title wraps the whole name, however many lines it
                takes — no clamp here by contract. */}
            <h1
              className="text-foreground min-w-0 text-xl font-semibold tracking-tight break-words sm:text-2xl"
              data-testid="banks-detail__name"
            >
              {bank.name}
            </h1>
            <div className="mt-1 flex min-w-0 items-center gap-2">
              <p
                className="text-muted-foreground font-mono text-sm uppercase break-words"
                data-testid="banks-detail__shortname"
              >
                {bank.shortName}
              </p>
              {isRecentlyCreated(bank.createdAt, dates) ? (
                <StatusBadge
                  variant="success"
                  label={t("status.new")}
                  className="banks-detail__new flex-none"
                  testId="banks-detail__new-badge"
                />
              ) : null}
            </div>
          </div>
        </div>
        <div className="flex flex-wrap items-center gap-2 sm:flex-nowrap">
          <Link
            href={safeHref(bankRoutes.edit(bank.id))}
            className={cn(buttonVariants({ variant: "outline", size: "sm" }))}
            data-icon="inline-start"
            data-testid="banks-detail__edit-button"
            aria-label={t("actions.editNamed", { name: bank.name })}
            title={t("actions.editNamed", { name: bank.name })}
          >
            <Pencil className="size-3.5" aria-hidden="true" />
            {t("actions.edit")}
          </Link>
          <DeleteBankButton
            id={bank.id}
            name={bank.name}
            accountCount={bank.accountCount}
            onDeleted={onDeleted}
            onError={onDeleteError}
          />
        </div>
      </header>

      {deleteProblem ? (
        <DeleteErrorPanel
          problem={deleteProblem}
          bankId={bank.id}
          onDismiss={onDismissDeleteError}
          onRefresh={onRefresh}
        />
      ) : null}

      <dl
        className="banks-detail__meta border-border bg-card grid grid-cols-1 gap-4 rounded-lg border p-4 sm:grid-cols-2"
        data-testid="banks-detail__meta"
      >
        <Field label={t("fields.name")} value={bank.name} testId="banks-detail__field-name" />
        <Field
          label={t("fields.code")}
          value={bank.shortName}
          valueClassName="font-mono text-xs uppercase"
          testId="banks-detail__field-shortname"
        />
        <Field
          label={t("fields.created")}
          value={dates.formatIsoToRelative(bank.createdAt)}
          valueTitle={dates.formatIsoToLocalDateTime(bank.createdAt)}
          icon={<Clock className="size-3.5" aria-hidden="true" />}
          testId="banks-detail__field-created"
        />
        <Field
          label={t("fields.updated")}
          value={dates.formatIsoToRelative(bank.updatedAt)}
          valueTitle={dates.formatIsoToLocalDateTime(bank.updatedAt)}
          icon={<RefreshCw className="size-3.5" aria-hidden="true" />}
          testId="banks-detail__field-updated"
        />
        <div className="banks-detail__field sm:col-span-2">
          <dt className="text-muted-foreground text-xs font-medium tracking-wide uppercase">
            {t("fields.associatedAccounts")}
          </dt>
          <dd className="mt-1 text-sm" data-testid="banks-detail__field-accounts">
            {bank.accountCount > 0 ? (
              <>
                {numbers.formatNumber(bank.accountCount)}
                {" · "}
                <Link
                  href={safeHref(bankRoutes.accounts(bank.id))}
                  className="inline-flex items-center text-[var(--erpify-brand)] any-pointer-coarse:min-h-11 hover:underline"
                >
                  {t("accounts.view")}
                </Link>
              </>
            ) : (
              <span className="text-muted-foreground">{t("accounts.none")}</span>
            )}
          </dd>
        </div>
        <div className="banks-detail__field sm:col-span-2">
          <dt className="text-muted-foreground text-xs font-medium tracking-wide uppercase">
            {t("fields.identifier")}
          </dt>
          <dd className="mt-1 flex items-center gap-2">
            <span
              className="banks-detail__id text-foreground min-w-0 truncate font-mono text-xs"
              data-testid="banks-detail__id"
            >
              {bank.id}
            </span>
            <CopyButton
              value={bank.id}
              iconOnly
              size="icon-sm"
              label={t("copyId.label")}
              copiedLabel={t("copyId.copied")}
              errorLabel={t("copyId.failed")}
              title={t("copyId.detail", { id: bank.id })}
              testId="banks-detail__id-copy"
            />
          </dd>
        </div>
      </dl>

      <RecordHistory
        resourceType={AuditResourceType.Bank}
        resourceId={bank.id}
        revision={bank.updatedAt}
        testIdPrefix="banks-detail-history"
      />
    </>
  );
}

function DeleteErrorPanel({
  problem,
  bankId,
  onDismiss,
  onRefresh,
}: Readonly<{
  problem: ProblemDetails;
  bankId: string;
  onDismiss: () => void;
  onRefresh: () => void;
}>) {
  const t = useTranslations("banks");
  const unknownDeleteWords = useUnknownDeleteWords(problem, { noun: t("noun.one") });
  // Typed recovery for a failed detail-page delete: a stale `bank-not-found`
  // heals by re-fetching; a `bank-in-use` (the count raced the backend) routes
  // to the accounts surface. A delete nobody can
  // say finished offers the refresh too. Other types carry no action.
  const recovery = ((): ReactNode => {
    if (problem.type === BankProblemType.NOT_FOUND || isOutcomeUnknown(problem)) {
      return (
        <Button
          type="button"
          variant="outline"
          size="sm"
          onClick={onRefresh}
          aria-label={t("actions.refresh")}
          title={t("actions.refreshHint")}
          data-testid="banks-detail__delete-error-refresh"
        >
          {t("actions.refresh")}
        </Button>
      );
    }
    if (problem.type === BankProblemType.IN_USE) {
      return (
        <Link
          href={safeHref(bankRoutes.accounts(bankId))}
          className={cn(buttonVariants({ variant: "outline", size: "sm" }))}
          aria-label={t("accounts.viewName")}
          title={t("accounts.viewHint")}
          data-testid="banks-detail__delete-error-view-accounts"
        >
          {t("accounts.view")}
        </Link>
      );
    }
    return undefined;
  })();
  return (
    <MutationError
      problem={problem}
      words={unknownDeleteWords}
      onDismiss={onDismiss}
      action={recovery}
      testId="banks-detail__delete-error"
    />
  );
}

function BackLink() {
  const t = useTranslations("banks");
  return (
    <Link
      href={bankRoutes.list}
      className="text-muted-foreground hover:text-foreground inline-flex items-center gap-1 any-pointer-coarse:min-h-11 text-xs"
      aria-label={t("detail.back")}
      title={t("detail.back")}
      data-testid="banks-detail__back-link"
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
    <div className="banks-detail__field">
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
