"use client";

import { useCallback, useEffect, useMemo, useRef, useState, type ReactNode } from "react";
import Link from "next/link";
import { useParams, useRouter } from "next/navigation";
import { ChevronLeft, Clock, Landmark, Pencil, RefreshCw, Trash2 } from "lucide-react";
import { container } from "@/context/shared/dependency-injection/infrastructure/Container";
import { FindBankAccount } from "@/context/backoffice/bankaccount/application/FindBankAccount";
import { DeleteBankAccount } from "@/context/backoffice/bankaccount/application/DeleteBankAccount";
import type { BankAccount } from "@/context/backoffice/bankaccount/domain/BankAccount";
import {
  bankAccountTopics,
  useBankAccountRealtime,
} from "@/context/backoffice/bankaccount/infrastructure/bankAccountRealtime";
import { BankAccountProblemType } from "@/context/backoffice/bankaccount/domain/BankAccountProblemType";
import { liveDocumentsOf } from "@/context/backoffice/bankaccount/domain/evidenceProblemMessage";
import { useCan } from "@/context/shared/access/application/useCan";
import { Permission } from "@/context/shared/access/domain/Permission";
import { HttpError } from "@/context/shared/http-client/domain/HttpError";
import { HttpStatus } from "@/context/shared/http-client/domain/HttpStatus";
import type { ProblemDetails } from "@/context/shared/error/domain/ProblemDetails";
import {
  CopyButton,
  CorrelationIdChip,
  DeleteResourceButton,
  EmptyState,
  MutationError,
  ProblemDisplay,
  StatusBadge,
} from "@/components/erpify";
import { Button } from "@/components/ui/button";
import { buttonVariants } from "@/components/ui/button-variants";
import { cn } from "@/components/cn";
import { uuidV7 } from "@/context/shared/uuid/infrastructure/uuidV7";
import { isUuid } from "@/context/shared/uuid/infrastructure/isUuid";
import { dateTimeProvider } from "@/context/shared/date-time-provider/infrastructure";
import { safeHref } from "@/context/shared/navigation/domain/safeHref";
import { toastNotifier } from "@/context/shared/notification/infrastructure/Toast";
import { ViewStatus } from "@/context/shared/view-state/domain/ViewState";
import { bankRoutes } from "../../banks/_lib/bankRoutes";
import { bankAccountRoutes } from "../_lib/bankAccountRoutes";
import { BANK_ACCOUNT_STATUS_LABEL, BANK_ACCOUNT_STATUS_VARIANT } from "../_lib/bankAccountStatus";
import { IbanCell } from "../../banks/[id]/accounts/_components/IbanCell";
import {
  BankAccountEvidenceSection,
  EVIDENCE_SECTION_ID,
} from "./_components/BankAccountEvidenceSection";

type State = ViewStatus;

/** Single source — the stale-delete Refresh focuses this CTA once the not-found state lands. */
const BACK_TO_LIST_TESTID = "bank-accounts-detail__back-to-list";

/** How many live evidence documents the account holds, as the refusal reports it. */
function liveEvidenceHeld(count: number | null): string {
  if (count === null) return "This account still holds evidence documents that are not erased.";
  const documents =
    count === 1 ? "1 evidence document that is" : `${count} evidence documents that are`;
  return `This account still holds ${documents} not erased.`;
}

/**
 * A delete refused because the account still holds live evidence speaks the remedy in English — the
 * count the server reports, and that each document has to be erased first. What the caller can do
 * about it depends on who they are: the Evidence section offers an erasure only for a document filed
 * by mistake, and only to a caller holding `document.erase`; anyone else is told it takes an
 * administrator. Every other refusal is rendered as the server sent it.
 */
function describeDeleteProblem(problem: ProblemDetails, canErase: boolean): ProblemDetails {
  if (problem.type !== BankAccountProblemType.HAS_LIVE_EVIDENCE) return problem;
  return {
    ...problem,
    title: `${liveEvidenceHeld(liveDocumentsOf(problem))} Each document must be erased before the account can be deleted.`,
    detail: canErase
      ? "A document filed by mistake can be erased from the Evidence section below. Erasing a document for any other reason is not available on this screen."
      : "Erasing a document is an administrator action. Ask an administrator to erase each document.",
  };
}

function genericProblem(detail: string): ProblemDetails {
  return {
    type: "about:blank",
    title: "Unexpected error",
    status: 0,
    detail,
    instance: uuidV7(),
    "correlation-id": uuidV7(),
  };
}

// Validate the route id as a UUID before it flows into the Mercure detail topic
// IRI (defense in depth): a malformed id never opens a junk subscription, and
// the detail fetch already rejects it with a 400/404. Subscribing to
// `bankAccountTopics.detail(id)` is what WIRES the per-account topic end-to-end.
function detailTopics(id: string): string[] {
  return id && isUuid(id) ? [bankAccountTopics.detail(id)] : [];
}

export default function BankAccountDetailPage() {
  const params = useParams<{ id: string }>();
  const router = useRouter();
  const id = params?.id ?? "";
  const [state, setState] = useState<State>(ViewStatus.LOADING);
  const [account, setAccount] = useState<BankAccount | null>(null);
  const [problem, setProblem] = useState<ProblemDetails | null>(null);
  const [revealed, setRevealed] = useState(false);
  const containerRef = useRef<HTMLDivElement>(null);
  // Set once a remote delete lands: suppress the detail UI (so the now-deleted id
  // never refetches into a "not found" flash) while we redirect to the list.
  const [redirecting, setRedirecting] = useState(false);

  // Always holds the id currently shown. An in-flight silent refetch started for a
  // previous id (a realtime `updated`/reconnect resolving after the route id
  // changed via back/forward) checks this and drops its result instead of
  // clobbering the newer account.
  const currentIdRef = useRef(id);

  // Reset state when the id changes to avoid a synchronous setState in an effect.
  const [prevId, setPrevId] = useState(id);
  if (id !== prevId) {
    setPrevId(id);
    setState(ViewStatus.LOADING);
    setAccount(null);
    setProblem(null);
    setRevealed(false);
  }

  // Keep the "current id" ref in sync so a silent refetch that resolves after the
  // route id changed can detect the change and drop its now-stale result.
  useEffect(() => {
    currentIdRef.current = id;
  }, [id]);

  // Suppress the detail UI and navigate to the list. Shared by the realtime
  // remote-delete path and the user-initiated delete so the gone id never
  // refetches into a "not found" flash while the redirect is in flight.
  const redirectToList = useCallback((): void => {
    setRedirecting(true);
    router.push(bankAccountRoutes.list);
  }, [router]);

  const handleDeleted = useCallback((): void => {
    toastNotifier.info("Account deleted", {
      description: "It was removed and is no longer available.",
    });
    redirectToList();
  }, [redirectToList]);

  // Loads the account by id. `silent` skips the LOADING flash and keeps the
  // current account on a transient failure (realtime reconcile / update refetch);
  // `isCancelled` lets a superseded load (id changed mid-flight) drop its result.
  const loadAccount = useCallback(
    async (options?: { silent?: boolean; isCancelled?: () => boolean }): Promise<void> => {
      if (!id || redirecting) return;
      try {
        const useCase = container.get<FindBankAccount>("BackOfficeFindBankAccount");
        const result = await useCase.run(id);
        if (options?.isCancelled?.() || currentIdRef.current !== id) return;
        setAccount(result);
        setState(ViewStatus.READY);
      } catch (err) {
        if (options?.isCancelled?.() || options?.silent) return;
        if (err instanceof HttpError) {
          setProblem(err.problem);
          setState(
            err.problem.status === HttpStatus.NOT_FOUND ? ViewStatus.NOT_FOUND : ViewStatus.ERROR,
          );
          return;
        }
        setProblem(genericProblem(err instanceof Error ? err.message : "Unknown error"));
        setState(ViewStatus.ERROR);
      }
    },
    [id, redirecting],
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
      if (event.id === id && !redirecting) {
        handleDeleted();
      }
    },
    onReconnect: () => {
      loadAccount({ silent: true });
    },
  });

  useEffect(() => {
    let cancelled = false;
    // Fire-and-forget: loadAccount handles its own errors, so the floating
    // promise is intentional.
    // eslint-disable-next-line react-hooks/set-state-in-effect
    loadAccount({ isCancelled: () => cancelled });
    return () => {
      cancelled = true;
    };
  }, [loadAccount]);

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
          Returning to the accounts list…
        </p>
      ) : null}

      {!redirecting && state === ViewStatus.LOADING ? (
        <p
          className="text-muted-foreground text-sm"
          role="status"
          aria-live="polite"
          data-testid="bank-accounts-detail__loading"
        >
          Loading account…
        </p>
      ) : null}

      {!redirecting && state === ViewStatus.NOT_FOUND && problem ? (
        <div data-testid="bank-accounts-detail__not-found">
          <EmptyState
            variant="first-run"
            heading="Account not found"
            description="We could not find an account with that id. It may have been deleted."
            action={
              <div className="flex flex-col items-center gap-2">
                <CorrelationIdChip id={problem["correlation-id"]} label="Error ID:" />
                <Link
                  href={bankAccountRoutes.list}
                  className={cn(buttonVariants())}
                  data-testid={BACK_TO_LIST_TESTID}
                >
                  Back to bank accounts
                </Link>
              </div>
            }
          />
        </div>
      ) : null}

      {!redirecting && state === ViewStatus.ERROR && problem ? (
        <div data-testid="bank-accounts-detail__error">
          <ProblemDisplay problem={problem} variant="panel" />
        </div>
      ) : null}

      {!redirecting && state === ViewStatus.READY && account ? (
        <BankAccountDetailReady
          account={account}
          revealed={revealed}
          onReveal={() => setRevealed(true)}
          onHide={() => setRevealed(false)}
          onDeleted={redirectToList}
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
}: Readonly<{
  account: BankAccount;
  revealed: boolean;
  onReveal: () => void;
  onHide: () => void;
  /** Runs after a successful delete — the owner suppresses the UI and redirects. */
  onDeleted: () => void;
}>) {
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
  // Stable per problem: MutationError refocuses whenever its problem changes identity.
  const shownDeleteProblem = useMemo(
    () =>
      deleteProblem === null
        ? null
        : describeDeleteProblem(deleteProblem, canEraseDocuments && canReadEvidence),
    [deleteProblem, canEraseDocuments, canReadEvidence],
  );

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
              label={BANK_ACCOUNT_STATUS_LABEL[account.status]}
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
            aria-label={`Edit account ${account.holderName}`}
            title={`Edit account ${account.holderName}`}
          >
            <Pencil className="size-3.5" aria-hidden="true" />
            Edit
          </Link>
          <DeleteResourceButton
            id={account.id}
            resourceLabel={account.holderName}
            entityNoun="account"
            testIdPrefix="bank-accounts-detail"
            trigger={
              <Button
                variant="outline"
                size="sm"
                data-icon="inline-start"
                className="text-destructive hover:text-destructive"
                data-testid="bank-accounts-detail__delete-button"
                aria-label="Delete account"
                title={`Delete account ${account.holderName}`}
              >
                <Trash2 className="size-3.5" aria-hidden="true" />
                Delete
              </Button>
            }
            onConfirmDelete={(accountId) =>
              container.get<DeleteBankAccount>("BackOfficeDeleteBankAccount").run(accountId)
            }
            onSuccess={() => {
              toastNotifier.success("Account deleted", { description: account.holderName });
              onDeleted();
            }}
            onError={setDeleteProblem}
            guard={{
              active: !isClosed,
              title: "Can't delete account",
              description: (
                <>
                  <span className="font-semibold">{account.holderName}</span> can&apos;t be deleted
                  — only <span className="font-semibold">closed</span> accounts may be removed. Set
                  its status to Closed first.
                </>
              ),
              action: (
                <Link
                  href={safeHref(bankAccountRoutes.edit(account.id))}
                  className={cn(buttonVariants({ size: "sm" }))}
                  data-icon="inline-start"
                  data-testid="bank-accounts-detail__delete-guard-edit"
                  aria-label="Edit account"
                  title={`Edit account ${account.holderName}`}
                >
                  Edit account
                </Link>
              ),
            }}
          />
        </div>
      </header>

      {shownDeleteProblem ? (
        <MutationError
          problem={shownDeleteProblem}
          onDismiss={() => setDeleteProblem(null)}
          action={
            shownDeleteProblem.type === BankAccountProblemType.HAS_LIVE_EVIDENCE &&
            canReadEvidence ? (
              <a
                href={`#${EVIDENCE_SECTION_ID}`}
                className={cn(buttonVariants({ variant: "outline", size: "sm" }))}
                aria-label="View evidence"
                title="Go to this account's evidence"
                data-testid="bank-accounts-detail__delete-error-evidence"
              >
                View evidence
              </a>
            ) : undefined
          }
          testId="bank-accounts-detail__delete-error"
        />
      ) : null}

      <dl
        className="bank-accounts-detail__meta border-border bg-card grid grid-cols-1 gap-4 rounded-lg border p-4 sm:grid-cols-2"
        data-testid="bank-accounts-detail__meta"
      >
        <Field
          label="Holder"
          value={account.holderName}
          testId="bank-accounts-detail__field-holder"
        />
        <div className="bank-accounts-detail__field">
          <dt className="text-muted-foreground text-xs font-medium tracking-wide uppercase">
            IBAN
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
          label="BIC"
          value={account.bic ?? "—"}
          valueClassName="font-mono text-xs uppercase"
          testId="bank-accounts-detail__field-bic"
        />
        <Field
          label="Alias"
          value={account.alias ?? "—"}
          testId="bank-accounts-detail__field-alias"
        />
        <Field
          label="Currency"
          value={account.currency}
          valueClassName="font-mono"
          testId="bank-accounts-detail__field-currency"
        />
        {bankId ? (
          <div className="bank-accounts-detail__field">
            <dt className="text-muted-foreground flex items-center gap-1.5 text-xs font-medium tracking-wide uppercase">
              <Landmark className="size-3.5" aria-hidden="true" />
              Bank
            </dt>
            <dd className="mt-1 text-sm">
              <Link
                href={safeHref(bankRoutes.detail(bankId))}
                className="text-[var(--erpify-brand)] hover:underline"
                data-testid="bank-accounts-detail__bank-link"
              >
                View bank
              </Link>
            </dd>
          </div>
        ) : null}
        {account.createdAt ? (
          <Field
            label="Created"
            value={dateTimeProvider.formatIsoToRelative(account.createdAt)}
            valueTitle={dateTimeProvider.formatIsoToLocalDateTime(account.createdAt)}
            icon={<Clock className="size-3.5" aria-hidden="true" />}
            testId="bank-accounts-detail__field-created"
          />
        ) : null}
        {account.updatedAt ? (
          <Field
            label="Updated"
            value={dateTimeProvider.formatIsoToRelative(account.updatedAt)}
            valueTitle={dateTimeProvider.formatIsoToLocalDateTime(account.updatedAt)}
            icon={<RefreshCw className="size-3.5" aria-hidden="true" />}
            testId="bank-accounts-detail__field-updated"
          />
        ) : null}
        <div className="bank-accounts-detail__field sm:col-span-2">
          <dt className="text-muted-foreground text-xs font-medium tracking-wide uppercase">
            Identifier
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
              label="Copy ID"
              copiedLabel="ID copied"
              errorLabel="Copy failed"
              title={`Copy account ID ${account.id}`}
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
    </>
  );
}

function BackLink() {
  return (
    <Link
      href={bankAccountRoutes.list}
      className="text-muted-foreground hover:text-foreground inline-flex items-center gap-1 text-xs"
      aria-label="Back to bank accounts"
      title="Back to bank accounts"
      data-testid="bank-accounts-detail__back-link"
    >
      <ChevronLeft className="size-3" aria-hidden="true" />
      Back to bank accounts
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
        className={cn("text-foreground mt-1 text-sm", valueClassName)}
        title={valueTitle}
        data-testid={testId}
      >
        {value}
      </dd>
    </div>
  );
}
