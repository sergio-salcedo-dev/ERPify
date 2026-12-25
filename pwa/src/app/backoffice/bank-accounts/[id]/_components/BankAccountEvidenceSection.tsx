"use client";

import { useCallback, useEffect, useMemo, useRef, useState, type ChangeEvent } from "react";
import Link from "next/link";
import { Download, Eye, FilePlus2, RefreshCw, Trash2 } from "lucide-react";
import { container } from "@/context/shared/dependency-injection/infrastructure/Container";
import {
  AttachBankAccountEvidence,
  EvidenceAttachFailure,
  EvidenceAttachStage,
  EvidenceProgressStage,
} from "@/context/backoffice/bankaccount/application/AttachBankAccountEvidence";
import type { ListBankAccountEvidence } from "@/context/backoffice/bankaccount/application/ListBankAccountEvidence";
import {
  EvidenceKind,
  type BankAccountEvidence,
  type EvidenceDocumentState,
} from "@/context/backoffice/bankaccount/domain/BankAccountEvidence";
import {
  evidenceAttachProblemMessage,
  isEvidenceOutcomeUnknown,
  isEvidenceRetryable,
} from "@/context/backoffice/bankaccount/domain/evidenceProblemMessage";
import { checkDocumentFile } from "@/context/shared/documents/domain/checkDocumentFile";
import {
  DOCUMENT_ERASER_KEY,
  ErasureReason,
  type DocumentEraser,
} from "@/context/shared/documents/domain/DocumentEraser";
import { documentEraseProblemMessage } from "@/context/shared/documents/domain/documentEraseProblemMessage";
import { MAX_DOCUMENT_MEBIBYTES } from "@/context/shared/documents/domain/documentLimits";
import type { DocumentUploadProgress } from "@/context/shared/documents/domain/DocumentUploader";
import {
  documentPreviewPagePath,
  isPreviewable,
} from "@/context/shared/documents/infrastructure/documentPreviewUrl";
import { documentReadUrl } from "@/context/shared/documents/infrastructure/documentReadUrl";
import { safeDownloadName } from "@/context/shared/documents/domain/safeDownloadName";
import type { ProblemDetails } from "@/context/shared/error/domain/ProblemDetails";
import { HttpError } from "@/context/shared/http-client/domain/HttpError";
import { HttpStatus } from "@/context/shared/http-client/domain/HttpStatus";
import { useDateTimeProvider } from "@/context/shared/date-time-provider/infrastructure/useDateTimeProvider";
import type { NumberFormatter } from "@/context/shared/number-formatter/domain/NumberFormatter";
import { useNumberFormatter } from "@/context/shared/number-formatter/infrastructure/useNumberFormatter";
import { toastNotifier } from "@/context/shared/notification/infrastructure/Toast";
import { uuidV7 } from "@/context/shared/uuid/infrastructure/uuidV7";
import {
  MutationError,
  ProblemDisplay,
  Spinner,
  StatusBadge,
  TruncatedText,
  type StatusBadgeVariant,
} from "@/components/erpify";
import { Button } from "@/components/ui/button";
import { buttonVariants } from "@/components/ui/button-variants";
import { cn } from "@/components/cn";
import { isRefusedPasswordProof } from "@/app/backoffice/_components/CurrentPasswordDialog";
import type { PasswordProof } from "@/context/shared/access/domain/PasswordProof";
import { EraseEvidenceDialog } from "./EraseEvidenceDialog";
import { Locale } from "@/context/shared/i18n/domain/Locale";

/** The section's anchor; it is focusable so an erasure that removes the focused control lands here. */
const EVIDENCE_SECTION_ID = "bank-account-evidence";

const STATE_LABEL: Record<EvidenceDocumentState, string> = {
  received: "Received",
  scanning: "Scanning",
  ready: "Ready",
  quarantined: "Quarantined",
  scan_failed: "Scan failed",
  erased: "Erased",
};

const STATE_VARIANT: Record<EvidenceDocumentState, StatusBadgeVariant> = {
  received: "info",
  scanning: "info",
  ready: "success",
  quarantined: "danger",
  scan_failed: "warning",
  erased: "neutral",
};

const KIND_LABEL: Record<EvidenceKind, string> = {
  [EvidenceKind.OWNERSHIP_CERTIFICATE]: "Ownership certificate",
};

/** The one kind this screen offers today; the retention it fixes is the domain's, not the user's. */
const OFFERED_KIND = EvidenceKind.OWNERSHIP_CERTIFICATE;

const BYTE_UNITS = ["B", "KB", "MB", "GB"] as const;

/**
 * A size for reading, in binary multiples (the cap is stated the same way). Unit and decimals are chosen
 * from the rounded value, so a size just under a boundary reads `1.0 MB` and never `1,024 KB`.
 */
export function formatByteSize(bytes: number, numbers: NumberFormatter): string {
  let value = bytes;
  let unit = 0;
  while (Math.round(value) >= 1024 && unit < BYTE_UNITS.length - 1) {
    value /= 1024;
    unit += 1;
  }
  const digits = unit === 0 || Math.round(value * 10) >= 100 ? 0 : 1;
  return `${numbers.formatNumber(value, digits)} ${BYTE_UNITS[unit]}`;
}

type ListState =
  | { readonly status: "loading" }
  | { readonly status: "ready"; readonly items: readonly BankAccountEvidence[] }
  | { readonly status: "forbidden" }
  | { readonly status: "error"; readonly problem: ProblemDetails };

type Busy =
  | {
      readonly stage: typeof EvidenceProgressStage.UPLOAD;
      readonly progress: DocumentUploadProgress | null;
    }
  | { readonly stage: typeof EvidenceProgressStage.FINISHING }
  | { readonly stage: typeof EvidenceProgressStage.ATTACH };

interface Failure {
  readonly problem: ProblemDetails;
  readonly stage: EvidenceAttachStage;
  /** Upload stage: the body had started, so the document may have been filed. */
  readonly contentSent: boolean;
  /** Attach stage: the document already filed, attached again without a second upload. */
  readonly documentId: string | null;
  readonly file: File;
}

const ADMIN_LOCATES = "An administrator can find it in the documents listing.";

function asProblem(error: unknown): ProblemDetails {
  if (error instanceof HttpError) return error.problem;
  return {
    type: "about:blank",
    title: "Unexpected error",
    status: 0,
    instance: uuidV7(),
    "correlation-id": uuidV7(),
  };
}

function uploadFailureDetail(failure: Failure, unknown: boolean): string {
  const { name } = failure.file;
  return unknown
    ? `It is not known whether "${name}" was filed. It may have been filed without being attached to this account. ${ADMIN_LOCATES}`
    : `"${name}" was not kept. Nothing was attached to the account.`;
}

function attachFailureDetail(failure: Failure, unknown: boolean): string {
  const { name } = failure.file;
  if (unknown) {
    return `"${name}" was filed as a document, but it is not known whether it was attached. The list above has been reloaded and shows the evidence actually attached.`;
  }
  return isEvidenceRetryable(failure.problem, failure)
    ? `"${name}" was filed as a document but is not attached to the account. Attaching it again will not upload it twice.`
    : `"${name}" was filed as a document but is not attached to the account. ${ADMIN_LOCATES}`;
}

function failureDetail(failure: Failure): string {
  const unknown = isEvidenceOutcomeUnknown(failure.problem, failure);
  return failure.stage === EvidenceAttachStage.UPLOAD
    ? uploadFailureDetail(failure, unknown)
    : attachFailureDetail(failure, unknown);
}

function describeFailure(failure: Failure): ProblemDetails {
  return {
    ...failure.problem,
    title: evidenceAttachProblemMessage(failure.problem, failure.stage),
    detail: failureDetail(failure),
  };
}

/** What a failed filing step left, read from whatever the use case threw. */
function failureFrom(error: unknown, file: File): Failure {
  if (error instanceof EvidenceAttachFailure) {
    return {
      problem: asProblem(error.cause),
      stage: error.stage,
      contentSent: error.contentSent,
      documentId: error.documentId,
      file,
    };
  }
  return {
    problem: asProblem(error),
    stage: EvidenceAttachStage.UPLOAD,
    contentSent: false,
    documentId: null,
    file,
  };
}

/** Which repeat the failure surface offers. */
type Recovery = "attach" | "upload" | null;

/**
 * The attach again with the filed document, a fresh upload, or none — never a blind re-upload when
 * the first may have filed the document.
 */
function recoveryFor(failure: Failure | null): Recovery {
  if (failure === null || !isEvidenceRetryable(failure.problem, failure)) return null;
  if (failure.stage === EvidenceAttachStage.UPLOAD) return "upload";
  return failure.documentId === null ? null : "attach";
}

function listStateFrom(error: unknown): ListState {
  const problem = asProblem(error);
  return problem.status === HttpStatus.FORBIDDEN
    ? { status: "forbidden" }
    : { status: "error", problem };
}

function busyFor(stage: EvidenceProgressStage): Busy {
  return stage === EvidenceProgressStage.UPLOAD ? { stage, progress: null } : { stage };
}

/** Progress counts only while sending: a late report must not pull a later stage back. */
function withProgress(current: Busy | null, progress: DocumentUploadProgress): Busy | null {
  return current?.stage === EvidenceProgressStage.UPLOAD
    ? { stage: EvidenceProgressStage.UPLOAD, progress }
    : current;
}

function uploadPercent(busy: Busy | null): number | null {
  if (busy?.stage !== EvidenceProgressStage.UPLOAD || busy.progress === null) return null;
  const { loaded, total } = busy.progress;
  return total > 0 ? Math.floor((loaded / total) * 100) : null;
}

function attachUseCase(): AttachBankAccountEvidence {
  return container.get<AttachBankAccountEvidence>("BackOfficeAttachBankAccountEvidence");
}

function documentEraser(): DocumentEraser {
  return container.get<DocumentEraser>(DOCUMENT_ERASER_KEY);
}

/** The server's refusal with an English headline; the problem itself is kept for copying. */
function describeEraseFailure(error: unknown): ProblemDetails {
  const problem = asProblem(error);
  return { ...problem, title: documentEraseProblemMessage(problem) };
}

function listUseCase(): ListBankAccountEvidence {
  return container.get<ListBankAccountEvidence>("BackOfficeListBankAccountEvidence");
}

/**
 * The evidence of one bank account: the documents attached to it, and — for a caller allowed to
 * file — a control that keeps an original file unchanged and attaches it. Rendered only for a
 * caller holding `bankAccount.readEvidence`; a 403 still lands on a quiet "no access" line, since
 * the session's permissions are a snapshot and the server is the authority.
 */
export function BankAccountEvidenceSection({
  accountId,
  canAttach,
  canErase,
  canDownload,
}: Readonly<{
  accountId: string;
  /** Uploading and attaching: `bankAccount.attachEvidence` plus `document.write`. */
  canAttach: boolean;
  /** Erasing a document filed by mistake: `document.erase`, which only an administrator holds. */
  canErase: boolean;
  canDownload: boolean;
}>) {
  const [list, setList] = useState<ListState>({ status: "loading" });
  const [eraseTarget, setEraseTarget] = useState<BankAccountEvidence | null>(null);
  const [eraseProblem, setEraseProblem] = useState<ProblemDetails | null>(null);
  const [busy, setBusy] = useState<Busy | null>(null);
  const [refusal, setRefusal] = useState<string | null>(null);
  const [failure, setFailure] = useState<Failure | null>(null);
  const inFlight = useRef(false);
  const sectionRef = useRef<HTMLElement>(null);
  // How the last erasure ended, read when its dialog closes: a ref, because it is consulted after
  // the render that closed the dialog has committed.
  const eraseOutcome = useRef<
    | { readonly kind: "erased" }
    | { readonly kind: "failed"; readonly problem: ProblemDetails }
    | null
  >(null);

  // Stable per failure, so MutationError's refocus-on-change fires once per failure.
  const failureProblem = useMemo(
    () => (failure === null ? null : describeFailure(failure)),
    [failure],
  );

  // Every load takes the next number, and only the latest may write: a refresh, a retry and the
  // reload after an attach can overlap, and an older answer arriving last would otherwise show a
  // list that is no longer true. Unmounting bumps it too, so nothing writes after the section left.
  const loadSequence = useRef(0);

  const load = useCallback(async (): Promise<void> => {
    loadSequence.current += 1;
    const sequence = loadSequence.current;
    const isStale = (): boolean => sequence !== loadSequence.current;
    try {
      const items = await listUseCase().run(accountId);
      if (!isStale()) setList({ status: "ready", items });
    } catch (error) {
      if (!isStale()) setList(listStateFrom(error));
    }
  }, [accountId]);

  useEffect(() => {
    const sequence = loadSequence;
    // Fire-and-forget: load resolves every failure into state, and sets it only after its request
    // settles, never synchronously in this effect.
    // eslint-disable-next-line react-hooks/set-state-in-effect
    void load();
    return () => {
      sequence.current += 1;
    };
  }, [load]);

  /** Runs one filing step, then refreshes the list; a failure lands in the persistent surface. */
  async function perform(file: File, step: () => Promise<unknown>, initial: Busy): Promise<void> {
    if (inFlight.current) return;
    inFlight.current = true;
    setRefusal(null);
    setFailure(null);
    // A new filing replaces whatever an earlier erasure reported about this list.
    setEraseProblem(null);
    setBusy(initial);
    try {
      await step();
      toastNotifier.success("Evidence attached", { description: file.name });
      await load();
    } catch (error) {
      const failed = failureFrom(error, file);
      setFailure(failed);
      // After an attach failure the list is the truth about what is attached.
      if (failed.stage === EvidenceAttachStage.ATTACH) void load();
    } finally {
      inFlight.current = false;
      setBusy(null);
    }
  }

  function attach(file: File): Promise<void> {
    return perform(
      file,
      () =>
        attachUseCase().run(accountId, file, OFFERED_KIND, {
          onStage: (stage) => setBusy(busyFor(stage)),
          onProgress: (progress) => setBusy((current) => withProgress(current, progress)),
        }),
      busyFor(EvidenceProgressStage.UPLOAD),
    );
  }

  function retryAttach(file: File, documentId: string): Promise<void> {
    return perform(
      file,
      () => attachUseCase().retryAttach(accountId, documentId, OFFERED_KIND),
      busyFor(EvidenceProgressStage.ATTACH),
    );
  }

  /**
   * Erases the document behind one row, with the reason a misfiling carries. A wrong password is
   * handed back to the dialog's field. Any other outcome resolves at once, so the dialog closes
   * without waiting for the reload it starts: the list then shows the document erased or, after a
   * failure, is the truth about it.
   */
  async function confirmErase(target: BankAccountEvidence, proof: PasswordProof): Promise<void> {
    setEraseProblem(null);
    try {
      await documentEraser().erase(target.documentId, ErasureReason.UPLOADED_IN_ERROR, proof);
      eraseOutcome.current = { kind: "erased" };
      toastNotifier.success("Document erased", {
        description: target.documentName ?? "Unnamed document",
      });
    } catch (error) {
      if (isRefusedPasswordProof(error)) throw error;
      eraseOutcome.current = { kind: "failed", problem: describeEraseFailure(error) };
      toastNotifier.error("Couldn't erase the document — see error details");
    }
    void load();
  }

  function openErase(item: BankAccountEvidence): void {
    eraseOutcome.current = null;
    setEraseTarget(item);
  }

  /**
   * After an erasure nothing is restored by the dialog: the owner places the focus itself once the
   * dialog has gone (see {@link eraseDialogClosed}). Without an outcome — a cancel — the trigger
   * takes it back as usual.
   */
  function eraseFinalFocus(): boolean {
    return eraseOutcome.current === null;
  }

  /**
   * Places the focus once nothing modal is left. After an erasure the row's Erase button is gone,
   * so the section takes it; a failure is shown only now, so its surface takes it.
   */
  function eraseDialogClosed(): void {
    const outcome = eraseOutcome.current;
    if (outcome === null) return;
    if (outcome.kind === "failed") setEraseProblem(outcome.problem);
    else sectionRef.current?.focus();
  }

  function handlePick(file: File): void {
    if (inFlight.current) return;
    const check = checkDocumentFile(file);
    if (!check.ok) {
      setFailure(null);
      setRefusal(check.message);
      return;
    }
    void attach(file);
  }

  return (
    <section
      ref={sectionRef}
      id={EVIDENCE_SECTION_ID}
      tabIndex={-1}
      className="bank-accounts-evidence outline-none border-border bg-card space-y-4 rounded-lg border p-4"
      aria-labelledby="bank-accounts-detail-evidence-heading"
      aria-busy={busy !== null || list.status === "loading"}
      data-testid="bank-accounts-detail__evidence"
    >
      <div className="bank-accounts-evidence__header space-y-1">
        <h2
          id="bank-accounts-detail-evidence-heading"
          className="text-foreground text-base font-semibold"
        >
          Evidence
        </h2>
        <p className="text-muted-foreground text-sm">
          Documents kept as proof about this account, stored exactly as they were uploaded.
        </p>
      </div>

      {eraseProblem === null ? null : (
        <MutationError
          problem={eraseProblem}
          writtenIn={Locale.EN}
          onDismiss={() => setEraseProblem(null)}
          testId="bank-accounts-detail__evidence-erase-error"
        />
      )}

      <EvidenceList
        list={list}
        canDownload={canDownload}
        onErase={canErase ? openErase : undefined}
        onRetry={() => {
          setList({ status: "loading" });
          void load();
        }}
        onRefresh={() => void load()}
      />

      <EraseEvidenceDialog
        target={eraseTarget}
        onClose={() => setEraseTarget(null)}
        onClosed={eraseDialogClosed}
        finalFocus={eraseFinalFocus}
        onConfirm={confirmErase}
      />

      {canAttach ? (
        <AttachControl
          busy={busy}
          refusal={refusal}
          failure={failure}
          failureProblem={failureProblem}
          onPick={handlePick}
          onDismiss={() => setFailure(null)}
          onRetryAttach={(file, documentId) => void retryAttach(file, documentId)}
          onRetryUpload={(file) => void attach(file)}
        />
      ) : null}
    </section>
  );
}

function EvidenceList({
  list,
  canDownload,
  onErase,
  onRetry,
  onRefresh,
}: Readonly<{
  list: ListState;
  canDownload: boolean;
  /** Offered per row, for a document not yet erased, only to a caller who may erase documents. */
  onErase?: (item: BankAccountEvidence) => void;
  onRetry: () => void;
  onRefresh: () => void;
}>) {
  switch (list.status) {
    case "loading":
      return (
        <p
          className="text-muted-foreground text-sm"
          data-testid="bank-accounts-detail__evidence-loading"
        >
          Loading evidence…
        </p>
      );
    case "forbidden":
      return (
        <p
          className="text-muted-foreground text-sm"
          data-testid="bank-accounts-detail__evidence-forbidden"
        >
          You don&apos;t have access to this account&apos;s evidence.
        </p>
      );
    case "error":
      return (
        <div data-testid="bank-accounts-detail__evidence-error">
          <ProblemDisplay
            problem={list.problem}
            variant="inline"
            action={
              <Button
                type="button"
                variant="outline"
                size="sm"
                onClick={onRetry}
                aria-label="Retry"
                title="Load the evidence again"
                data-testid="bank-accounts-detail__evidence-retry"
              >
                <RefreshCw className="size-3.5" aria-hidden="true" />
                Retry
              </Button>
            }
          />
        </div>
      );
    case "ready":
      return (
        <ReadyEvidenceList
          items={list.items}
          canDownload={canDownload}
          onErase={onErase}
          onRefresh={onRefresh}
        />
      );
  }
}

function ReadyEvidenceList({
  items,
  canDownload,
  onErase,
  onRefresh,
}: Readonly<{
  items: readonly BankAccountEvidence[];
  canDownload: boolean;
  onErase?: (item: BankAccountEvidence) => void;
  onRefresh: () => void;
}>) {
  return (
    <>
      <div className="flex justify-end">
        <Button
          type="button"
          variant="ghost"
          size="sm"
          onClick={onRefresh}
          aria-label="Refresh"
          title="Refresh the evidence list"
          data-testid="bank-accounts-detail__evidence-refresh"
        >
          <RefreshCw className="size-3.5" aria-hidden="true" />
          Refresh
        </Button>
      </div>
      {items.length === 0 ? (
        <p
          className="text-muted-foreground text-sm"
          data-testid="bank-accounts-detail__evidence-empty"
        >
          No evidence attached yet.
        </p>
      ) : (
        <ul
          className="bank-accounts-evidence__list divide-border divide-y"
          data-testid="bank-accounts-detail__evidence-list"
        >
          {items.map((item) => (
            <EvidenceRow key={item.id} item={item} canDownload={canDownload} onErase={onErase} />
          ))}
        </ul>
      )}
    </>
  );
}

function AttachControl({
  busy,
  refusal,
  failure,
  failureProblem,
  onPick,
  onDismiss,
  onRetryAttach,
  onRetryUpload,
}: Readonly<{
  busy: Busy | null;
  refusal: string | null;
  failure: Failure | null;
  failureProblem: ProblemDetails | null;
  onPick: (file: File) => void;
  onDismiss: () => void;
  onRetryAttach: (file: File, documentId: string) => void;
  onRetryUpload: (file: File) => void;
}>) {
  const inputRef = useRef<HTMLInputElement>(null);

  function handleChange(event: ChangeEvent<HTMLInputElement>): void {
    const file = event.target.files?.[0];
    // Cleared so the same file can be picked again after a failure.
    event.target.value = "";
    if (file) onPick(file);
  }

  return (
    <div
      className="bank-accounts-evidence__attach border-border space-y-2 border-t pt-4"
      data-testid="bank-accounts-detail__evidence-attach"
    >
      <p className="text-foreground text-sm font-medium">
        Attach evidence: {KIND_LABEL[OFFERED_KIND]}
      </p>
      <p
        id="bank-accounts-detail-evidence-help"
        className="text-muted-foreground text-xs"
        data-testid="bank-accounts-detail__evidence-help"
      >
        {`The original file is kept unchanged, byte for byte, as evidence — it is never converted or re-encoded. Any file type, up to ${MAX_DOCUMENT_MEBIBYTES} MB.`}
      </p>
      <input
        ref={inputRef}
        type="file"
        hidden
        disabled={busy !== null}
        onChange={handleChange}
        data-testid="bank-accounts-detail__evidence-input"
      />
      <div className="flex flex-wrap items-center gap-3">
        <Button
          type="button"
          variant="outline"
          size="sm"
          disabled={busy !== null}
          aria-label="Attach evidence"
          aria-describedby="bank-accounts-detail-evidence-help"
          title={`Attach an original file as ${KIND_LABEL[OFFERED_KIND].toLowerCase()} evidence`}
          onClick={() => inputRef.current?.click()}
          data-testid="bank-accounts-detail__evidence-attach-button"
        >
          {busy === null ? <FilePlus2 className="size-4" aria-hidden="true" /> : <Spinner />}
          Attach original file
        </Button>
        <AttachProgress busy={busy} />
      </div>
      {refusal === null ? null : (
        <p
          role="alert"
          className="text-destructive text-sm"
          data-testid="bank-accounts-detail__evidence-refusal"
        >
          {refusal}
        </p>
      )}
      {failure === null || failureProblem === null ? null : (
        <MutationError
          problem={failureProblem}
          writtenIn={Locale.EN}
          onDismiss={onDismiss}
          action={
            recoveryFor(failure) === null ? undefined : (
              <RecoveryButton
                failure={failure}
                disabled={busy !== null}
                onRetryAttach={onRetryAttach}
                onRetryUpload={onRetryUpload}
              />
            )
          }
          testId="bank-accounts-detail__evidence-attach-error"
        />
      )}
    </div>
  );
}

function AttachProgress({ busy }: Readonly<{ busy: Busy | null }>) {
  const numbers = useNumberFormatter();
  if (busy === null) return null;
  if (busy.stage === EvidenceProgressStage.FINISHING) {
    return (
      <span
        className="text-muted-foreground text-sm"
        data-testid="bank-accounts-detail__evidence-finishing"
      >
        Finishing upload…
      </span>
    );
  }
  if (busy.stage === EvidenceProgressStage.ATTACH) {
    return (
      <span
        className="text-muted-foreground text-sm"
        data-testid="bank-accounts-detail__evidence-attaching"
      >
        Attaching…
      </span>
    );
  }
  const percent = uploadPercent(busy);
  return (
    <div className="flex items-center gap-2">
      <progress
        className="bank-accounts-evidence__progress h-2 w-40"
        max={100}
        value={percent ?? undefined}
        aria-label="Upload progress"
        data-testid="bank-accounts-detail__evidence-progress"
      />
      <span className="text-muted-foreground text-sm tabular-nums">
        {percent === null ? "Uploading…" : numbers.formatPercentage(percent)}
      </span>
    </div>
  );
}

function RecoveryButton({
  failure,
  disabled,
  onRetryAttach,
  onRetryUpload,
}: Readonly<{
  failure: Failure;
  disabled: boolean;
  onRetryAttach: (file: File, documentId: string) => void;
  onRetryUpload: (file: File) => void;
}>) {
  const recovery = recoveryFor(failure);
  const { documentId, file } = failure;
  if (recovery === "attach" && documentId !== null) {
    return (
      <Button
        type="button"
        variant="outline"
        size="sm"
        disabled={disabled}
        aria-label="Try attaching again"
        title={`Attach ${file.name} again, without uploading it again`}
        onClick={() => onRetryAttach(file, documentId)}
        data-testid="bank-accounts-detail__evidence-retry-attach"
      >
        Try attaching again
      </Button>
    );
  }
  if (recovery === "upload") {
    return (
      <Button
        type="button"
        variant="outline"
        size="sm"
        disabled={disabled}
        aria-label="Try again"
        title={`Try uploading ${file.name} again`}
        onClick={() => onRetryUpload(file)}
        data-testid="bank-accounts-detail__evidence-retry-upload"
      >
        Try again
      </Button>
    );
  }
  return null;
}

function EvidenceRow({
  item,
  canDownload,
  onErase,
}: Readonly<{
  item: BankAccountEvidence;
  canDownload: boolean;
  onErase?: (item: BankAccountEvidence) => void;
}>) {
  const dates = useDateTimeProvider();
  const numbers = useNumberFormatter();
  const name = item.documentName ?? "Unnamed document";
  const href =
    canDownload && item.documentState === "ready" ? documentReadUrl(item.documentId) : null;
  // Whoever may read the original may see its pages: the same permission gates both routes.
  const previewHref =
    href !== null && isPreviewable(item.documentName)
      ? documentPreviewPagePath(item.documentId)
      : null;
  return (
    <li
      className="bank-accounts-evidence__item flex flex-wrap items-center gap-x-4 gap-y-1 py-2"
      data-testid={`bank-accounts-detail__evidence-item-${item.id}`}
    >
      <TruncatedText
        value={name}
        focusScopeSelector="li"
        className="text-foreground min-w-0 flex-1 text-sm font-medium"
        testId={`bank-accounts-detail__evidence-name-${item.id}`}
      />
      <span className="text-muted-foreground text-xs">
        {item.kind === null ? "Unknown kind" : KIND_LABEL[item.kind]}
      </span>
      <StatusBadge
        variant={item.documentState === null ? "neutral" : STATE_VARIANT[item.documentState]}
        label={item.documentState === null ? "Unknown" : STATE_LABEL[item.documentState]}
        testId={`bank-accounts-detail__evidence-state-${item.id}`}
      />
      <span
        className="text-muted-foreground text-xs tabular-nums"
        data-testid={`bank-accounts-detail__evidence-size-${item.id}`}
      >
        {item.documentSizeBytes === null ? "—" : formatByteSize(item.documentSizeBytes, numbers)}
      </span>
      <span
        className="text-muted-foreground text-xs"
        title={dates.formatIsoToLocalDateTime(item.attachedAt)}
        data-testid={`bank-accounts-detail__evidence-attached-${item.id}`}
      >
        {dates.formatIsoToRelative(item.attachedAt)}
      </span>
      {previewHref === null ? null : (
        // The application's own preview page, never the API route and never an embedded image here:
        // each view is audited and the first one renders the page, so it happens only when asked for.
        <Link
          href={previewHref}
          className={cn(buttonVariants({ variant: "ghost", size: "sm" }))}
          aria-label="Preview"
          title={`Preview the first page of ${name}`}
          data-testid={`bank-accounts-detail__evidence-preview-${item.id}`}
        >
          <Eye className="size-3.5" aria-hidden="true" />
          Preview
        </Link>
      )}
      {href === null ? null : (
        <a
          href={href}
          // The read route sends `Content-Disposition: attachment` with no filename (the name is sealed
          // server-side). The opened name names the saved file only when it passes the allowlist;
          // anything else downloads unnamed rather than handing a person-supplied string to the attribute.
          download={safeDownloadName(item.documentName) ?? true}
          className={cn(buttonVariants({ variant: "ghost", size: "sm" }))}
          aria-label="Download"
          title={`Download ${name}`}
          data-testid={`bank-accounts-detail__evidence-download-${item.id}`}
        >
          <Download className="size-3.5" aria-hidden="true" />
          Download
        </a>
      )}
      {onErase === undefined || item.documentState === "erased" ? null : (
        <Button
          type="button"
          variant="ghost"
          size="sm"
          className="text-destructive"
          onClick={() => onErase(item)}
          aria-label="Erase"
          title={`Erase ${name} because it was filed by mistake`}
          data-testid={`bank-accounts-detail__evidence-erase-${item.id}`}
        >
          <Trash2 className="size-3.5" aria-hidden="true" />
          Erase
        </Button>
      )}
    </li>
  );
}
