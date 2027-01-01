"use client";

import { isDeadCursor } from "@/context/shared/search/application/isDeadCursor";
import { useCallback, useEffect, useMemo, useRef, useState, type ReactNode } from "react";
import { useTranslations } from "next-intl";
import Link from "next/link";
import { useParams } from "next/navigation";
import { ArrowLeft, Plus } from "lucide-react";
import { container } from "@/context/shared/dependency-injection/infrastructure/Container";
import { SearchBankAccounts } from "@/context/backoffice/bankaccount/application/SearchBankAccounts";
import type { BankAccountSearchNavigator } from "@/context/backoffice/bankaccount/application/BankAccountSearchNavigator";
import type { BankAccount } from "@/context/backoffice/bankaccount/domain/BankAccount";
import { BankAccountProblemType } from "@/context/backoffice/bankaccount/domain/BankAccountProblemType";
import {
  bankAccountTopics,
  useBankAccountRealtime,
} from "@/context/backoffice/bankaccount/infrastructure/bankAccountRealtime";
import { isOutcomeUnknown } from "@/context/shared/http-client/domain/isOutcomeUnknown";
import type { ProblemDetails } from "@/context/shared/error/domain/ProblemDetails";
import { problemOf } from "@/context/shared/error/infrastructure/problemOf";
import type { PageEnvelope } from "@/context/shared/search/domain";
import { HttpStatus } from "@/context/shared/http-client/domain/HttpStatus";
import { ViewStatus } from "@/context/shared/view-state/domain/ViewState";
import { AsyncBoundary, MutationError, useUnknownDeleteWords } from "@/components/erpify";
import { Button } from "@/components/ui/button";
import { buttonVariants } from "@/components/ui/button-variants";
import { cn } from "@/components/cn";
import { safeHref } from "@/context/shared/navigation/domain/safeHref";
import { toastNotifier } from "@/context/shared/notification/infrastructure/Toast";
import { uuidV7 } from "@/context/shared/uuid/infrastructure/uuidV7";
import { isUuid } from "@/context/shared/uuid/infrastructure/isUuid";
import { bankRoutes } from "../../_lib/bankRoutes";
import { bankAccountRoutes } from "./_lib/bankAccountRoutes";
import { BankAccountsTable } from "./_components/BankAccountsTable";
import { BankAccountsListSkeleton } from "./_components/BankAccountsListSkeleton";
import { BankAccountsPagination } from "./_components/BankAccountsPagination";
import { BANK_ACCOUNTS_PAGE_SIZE_DEFAULT, type BankAccountsPageSize } from "./_lib/paginate";

type State = ViewStatus;

const INVALID_BANK_ID = "invalid-uuid";

/** Client-side guard problem: a malformed bank id never reaches the network. Its words are given where it is shown. */
function invalidUuidProblem(): ProblemDetails {
  return {
    type: INVALID_BANK_ID,
    title: "",
    status: HttpStatus.BAD_REQUEST,
    instance: uuidV7(),
    "correlation-id": uuidV7(),
  };
}

/** The page behind a server link, or the first page of the bank's accounts. */
function readAccounts(bankId: string, link: string | null, pageSize: BankAccountsPageSize) {
  return link === null
    ? container
        .get<SearchBankAccounts>("BackOfficeSearchBankAccounts")
        .run(bankId, { filters: [], sort: null, limit: pageSize })
    : container
        .get<BankAccountSearchNavigator>("BackOfficeBankAccountSearchNavigator")
        .follow(link);
}

/** The link out of an emptied page, or null when it leads nowhere new. */
function untriedLinkOf(
  links: PageEnvelope["links"],
  current: string | null,
  tried: ReadonlySet<string>,
): string | null {
  const link = links.prev ?? links.next;
  return link && link !== current && !tried.has(link) ? link : null;
}

export default function BankAccountsPage() {
  const t = useTranslations("bankAccounts");
  const routes = useTranslations("routes");
  const banks = useTranslations("banks");
  const params = useParams<{ id: string }>();
  const id = params?.id ?? "";

  const [state, setState] = useState<State>(ViewStatus.LOADING);
  const [accounts, setAccounts] = useState<BankAccount[]>([]);
  const [pagination, setPagination] = useState<PageEnvelope | null>(null);
  const [problem, setProblem] = useState<ProblemDetails | null>(null);
  // Persistent error of a delete mutation (the dialog closes itself on failure;
  // the problem lands here, above the table). `itemId` drives the typed recovery
  // (a 409 `bank-account-not-closed` deep-links to that account's edit form).
  const [deleteError, setDeleteError] = useState<{
    problem: ProblemDetails;
    itemId: string;
  } | null>(null);
  const [pageSize, setPageSize] = useState<BankAccountsPageSize>(BANK_ACCOUNTS_PAGE_SIZE_DEFAULT);

  // The server-issued link that produced the current view, or null for the
  // first page (a plain query). A page step replays a server link verbatim; a
  // page-size change resets it to null (back to the first page). The link is an
  // opaque transport token — forwarded verbatim, never parsed.
  const [activeLink, setActiveLink] = useState<string | null>(null);
  // Monotonic request token: a slow in-flight response whose token is no longer
  // current is discarded, so a fast page click never lets an older result win.
  const seqRef = useRef(0);
  // True while the reader waits for a load they can see.
  const awaitedRef = useRef(false);
  // The links already followed out of an emptied page since the last one with rows: an API that keeps
  // answering with empty pages is asked once for each.
  const recoveryLinksRef = useRef<Set<string>>(new Set());
  const mountedRef = useRef(true);
  const containerRef = useRef<HTMLDivElement>(null);
  useEffect(() => {
    mountedRef.current = true;
    return () => {
      mountedRef.current = false;
    };
  }, []);

  const loadAccounts = useCallback(
    async (options?: { silent?: boolean }) => {
      const seq = ++seqRef.current;
      const isSuperseded = (): boolean => !mountedRef.current || seq !== seqRef.current;
      // A silent reload (realtime / post-delete reconcile) skips the LOADING flash
      // and keeps the current rows on a transient failure.
      if (!options?.silent) {
        awaitedRef.current = true;
        setState(ViewStatus.LOADING);
        setProblem(null);
      }
      // A malformed id is a request-target error — never hit the network with it.
      if (!isUuid(id)) {
        setProblem(invalidUuidProblem());
        setState(ViewStatus.ERROR);
        return;
      }
      try {
        const result = await readAccounts(id, activeLink, pageSize);
        if (isSuperseded()) return;
        if (result.accounts.length > 0) {
          recoveryLinksRef.current.clear();
        } else {
          // The last row of a later page is gone: go to a page that still has some.
          const recoveryLink = untriedLinkOf(result.links, activeLink, recoveryLinksRef.current);
          if (recoveryLink !== null) {
            recoveryLinksRef.current.add(recoveryLink);
            setActiveLink(recoveryLink);
            return;
          }
        }
        awaitedRef.current = false;
        setAccounts(result.accounts);
        setPagination({
          hasNext: result.hasNext,
          hasPrev: result.hasPrev,
          count: result.count,
          links: result.links,
        });
        setProblem(null);
        setState(ViewStatus.READY);
      } catch (err) {
        if (isSuperseded()) return;
        // A dead cursor is not an error of the list: drop it and let the load effect read the first page.
        // Only a followed link restarts, so a request that carried no cursor cannot loop.
        if (activeLink !== null && isDeadCursor(err)) {
          setActiveLink(null);
          return;
        }
        // A refresh that took the place of a load the reader is waiting for owes them its outcome.
        if (!awaitedRef.current) return;
        awaitedRef.current = false;
        setProblem(problemOf(err));
        setState(ViewStatus.ERROR);
      }
    },
    [id, pageSize, activeLink],
  );

  useEffect(() => {
    // eslint-disable-next-line react-hooks/set-state-in-effect
    loadAccounts();
  }, [loadAccounts]);

  // Reset to the first page when the page size changes, adjusting state during
  // render so the stale cursor never reaches the wire.
  const [prevPageSize, setPrevPageSize] = useState(pageSize);
  if (pageSize !== prevPageSize) {
    setPrevPageSize(pageSize);
    setActiveLink(null);
  }

  // A load replaces the rows, and with them the control that asked for it and the row a failed delete
  // speaks of: the focus moves to the page and the old error is dropped.
  const leaveRows = (): void => {
    containerRef.current?.focus();
    setDeleteError(null);
  };
  const navigateTo = (link: string | null | undefined): void => {
    if (!link) return;
    leaveRows();
    setActiveLink(link);
  };
  const reload = (): void => {
    leaveRows();
    // Fire-and-forget: loadAccounts handles its own errors.
    void loadAccounts();
  };

  // Armed by a delete: once its row is gone, the focus that was inside it goes to the page.
  const pendingDeleteFocusRef = useRef(false);
  useEffect(() => {
    if (!pendingDeleteFocusRef.current) return;
    pendingDeleteFocusRef.current = false;
    containerRef.current?.focus();
  }, [accounts]);

  // Real-time sync (Mercure): another client's create/update/delete on this
  // bank's accounts reconciles by a SILENT refetch of the current page — the
  // minimal payload carries no account data, so the IBAN never travels. A
  // reconnect after a drop reconciles the same way. The route id is guarded as a
  // UUID before it flows into the topic IRI so a malformed id never subscribes.
  useBankAccountRealtime(id && isUuid(id) ? [bankAccountTopics.collection(id)] : [], {
    onCreated: () => {
      loadAccounts({ silent: true });
    },
    onUpdated: () => {
      loadAccounts({ silent: true });
    },
    onDeleted: () => {
      loadAccounts({ silent: true });
    },
    onReconnect: () => {
      loadAccounts({ silent: true });
    },
  });

  const handleAccountDeleted = useCallback(
    (deletedId: string) => {
      setDeleteError(null);
      const deleted = accounts.find((account) => account.id === deletedId);
      toastNotifier.success(
        t("list.deleted"),
        deleted ? { description: deleted.holderName } : undefined,
      );
      pendingDeleteFocusRef.current = true;
      setAccounts((current) => current.filter((account) => account.id !== deletedId));
      loadAccounts({ silent: true });
    },
    [accounts, loadAccounts, t],
  );

  const handleAccountDeleteFailed = useCallback((itemId: string, failure: ProblemDetails) => {
    setDeleteError({ problem: failure, itemId });
  }, []);

  const tableMutations = useMemo(
    () => ({
      bankId: id,
      onAccountDeleted: handleAccountDeleted,
      onAccountDeleteFailed: handleAccountDeleteFailed,
    }),
    [id, handleAccountDeleted, handleAccountDeleteFailed],
  );

  const unknownDeleteWords = useUnknownDeleteWords(deleteError?.problem, {
    noun: t("noun.one"),
  });

  // Typed recovery in the persistent error surface: a stale 404 heals via a
  // refresh; a 409 `bank-account-not-closed` deep-links to the account's edit
  // form so the user can set it to CLOSED first. A delete nobody can
  // say finished offers the refresh too. Other types carry no action.
  const deleteRecoveryAction = ((): ReactNode => {
    if (!deleteError) return undefined;
    if (
      deleteError.problem.type === BankAccountProblemType.NOT_FOUND ||
      isOutcomeUnknown(deleteError.problem)
    ) {
      return (
        <Button
          type="button"
          variant="outline"
          size="sm"
          onClick={reload}
          aria-label={t("list.refresh")}
          title={t("list.refreshHint")}
          data-testid="bank-accounts__delete-error-refresh"
        >
          {t("list.refresh")}
        </Button>
      );
    }
    if (deleteError.problem.type === BankAccountProblemType.NOT_CLOSED) {
      return (
        <Link
          href={safeHref(bankAccountRoutes.edit(id, deleteError.itemId))}
          className={cn(buttonVariants({ variant: "outline", size: "sm" }))}
          aria-label={t("actions.editAccount")}
          title={t("actions.editToClose")}
          data-testid="bank-accounts__delete-error-edit"
        >
          {t("actions.editAccount")}
        </Link>
      );
    }
    return undefined;
  })();

  // The malformed id is this page's own finding, so it is told in the reader's language, like a failure
  // of the page itself; every other problem speaks for itself.
  const isInvalidBankId = problem?.type === INVALID_BANK_ID && !isUuid(id);
  const errorWords = isInvalidBankId
    ? { title: t("ofBank.invalidBank"), detail: t("ofBank.invalidBankDetail") }
    : undefined;

  // An empty result with no navigation affordance reads as first-run empty; an
  // empty page that still offers a step stays READY so the controls render.
  const boundaryState = useMemo<State>(() => {
    if (state === ViewStatus.LOADING || state === ViewStatus.ERROR) return state;
    const hasNavAffordance = (pagination?.hasPrev ?? false) || (pagination?.hasNext ?? false);
    return accounts.length === 0 && !hasNavAffordance ? ViewStatus.EMPTY : ViewStatus.READY;
  }, [state, accounts.length, pagination]);

  return (
    <div
      ref={containerRef}
      tabIndex={-1}
      className="bank-accounts mx-auto w-full max-w-[90rem] space-y-4 outline-none sm:space-y-6"
      data-testid="bank-accounts"
      data-state={boundaryState}
    >
      <header className="bank-accounts__header flex flex-col gap-3">
        <Link
          href={safeHref(bankRoutes.detail(id))}
          className={cn(
            buttonVariants({ variant: "ghost", size: "sm" }),
            "bank-accounts__back w-fit",
          )}
          data-icon="inline-start"
          data-testid="bank-accounts__back"
          aria-label={t("ofBank.back")}
          title={t("ofBank.back")}
        >
          <ArrowLeft className="size-3.5" aria-hidden="true" />
          {t("ofBank.back")}
        </Link>
        <div className="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
          <div className="bank-accounts__heading min-w-0">
            <h1
              className="text-foreground text-xl font-semibold tracking-tight sm:text-2xl"
              data-testid="bank-accounts__title"
            >
              {banks("fields.associatedAccounts")}
            </h1>
            <p className="text-muted-foreground mt-1 text-sm" data-testid="bank-accounts__subtitle">
              {t("ofBank.subtitle")}
            </p>
          </div>
          <Link
            href={safeHref(bankAccountRoutes.new(id))}
            className={cn(
              buttonVariants({ size: "sm" }),
              "bank-accounts__new-button w-full sm:w-auto",
            )}
            data-icon="inline-start"
            data-testid="bank-accounts__new-button"
            aria-label={t("ofBank.create")}
            title={t("ofBank.create")}
          >
            <Plus className="size-3.5" aria-hidden="true" />
            {routes("newAccount")}
          </Link>
        </div>
      </header>

      {deleteError ? (
        <MutationError
          problem={deleteError.problem}
          words={unknownDeleteWords}
          onDismiss={() => setDeleteError(null)}
          action={deleteRecoveryAction}
          testId="bank-accounts__delete-error"
        />
      ) : null}

      <AsyncBoundary
        state={boundaryState}
        data={accounts}
        error={problem ?? undefined}
        errorWords={errorWords}
        loading={<BankAccountsListSkeleton rows={Math.min(pageSize, 8)} />}
        errorAction={
          // Reading again cannot mend an address that names no bank.
          isInvalidBankId ? undefined : (
            <Button
              type="button"
              variant="outline"
              size="sm"
              onClick={reload}
              title={t("list.retryName")}
              aria-label={t("list.retryName")}
              data-testid="bank-accounts__retry"
            >
              {t("list.retry")}
            </Button>
          )
        }
        emptyVariant="first-run"
        emptyHeading={t("ofBank.emptyHeading")}
        emptyDescription={t("ofBank.emptyDescription")}
        emptyAction={
          <Link
            href={safeHref(bankAccountRoutes.new(id))}
            className={cn(buttonVariants())}
            aria-label={t("ofBank.create")}
            title={t("ofBank.create")}
            data-testid="bank-accounts__empty-new"
          >
            {routes("newAccount")}
          </Link>
        }
      >
        {(data) => (
          <>
            <BankAccountsTable accounts={data} mutations={tableMutations} />
            <BankAccountsPagination
              pageSize={pageSize}
              hasPrev={pagination?.hasPrev ?? false}
              hasNext={pagination?.hasNext ?? false}
              onPrev={() => navigateTo(pagination?.links.prev)}
              onNext={() => navigateTo(pagination?.links.next)}
              onPageSizeChange={(next) => {
                leaveRows();
                setPageSize(next);
              }}
            />
          </>
        )}
      </AsyncBoundary>
    </div>
  );
}
