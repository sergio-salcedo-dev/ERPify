import { useMemo } from "react";
import { useTranslations } from "next-intl";
import type { SurfaceWords } from "@/components/erpify";
import {
  EvidenceKind,
  type EvidenceDocumentState,
} from "@/context/backoffice/bankaccount/domain/BankAccountEvidence";
import {
  EvidenceAttachReason,
  EvidenceAttachStage,
  evidenceAttachProblemReason,
  isEvidenceOutcomeUnknown,
  isEvidenceRetryable,
  type EvidenceFailureContext,
} from "@/context/backoffice/bankaccount/domain/evidenceProblemReason";
import { DocumentFileRefusal } from "@/context/shared/documents/domain/checkDocumentFile";
import {
  DocumentEraseReason,
  documentEraseProblemReason,
} from "@/context/shared/documents/domain/documentEraseProblemReason";
import { MAX_DOCUMENT_MEBIBYTES } from "@/context/shared/documents/domain/documentLimits";
import {
  retryAfterSecondsOf,
  type ProblemDetails,
} from "@/context/shared/error/domain/ProblemDetails";

/** A failed filing step, with the name of the file it was about. */
export interface EvidenceFailure extends EvidenceFailureContext {
  readonly problem: ProblemDetails;
  readonly fileName: string;
}

/** The erasures that may or may not have happened. */
const UNKNOWN_ERASURES: ReadonlySet<DocumentEraseReason> = new Set([
  DocumentEraseReason.UNKNOWN,
  DocumentEraseReason.MAY_COMPLETE,
]);

/** What the evidence section says, in the reader's language. */
export interface EvidenceCopy {
  readonly states: Readonly<Record<EvidenceDocumentState, string>>;
  readonly kinds: Readonly<Record<EvidenceKind, string>>;
  /** Why a chosen file was refused before anything was sent. */
  readonly refused: (reason: DocumentFileRefusal) => string;
  /** What went wrong in a failed filing step. */
  readonly attachFailed: (problem: ProblemDetails, stage: EvidenceAttachStage) => string;
  /** What became of the file, a separate question from what went wrong. */
  readonly afterFailure: (failure: EvidenceFailure) => string;
  /**
   * Why an erasure failed, over the problem's own detail. An outcome nobody knows shows none: the title says to check
   * the document first, and the transport's detail says to try again.
   */
  readonly eraseFailed: (problem: ProblemDetails) => SurfaceWords;
  /** The passing notice of an erasure that did not end well; the surface explains it. */
  readonly eraseNotice: (problem: ProblemDetails) => string;
}

export function useEvidenceCopy(): EvidenceCopy {
  const t = useTranslations("bankAccounts");

  return useMemo(() => {
    const max = MAX_DOCUMENT_MEBIBYTES;

    const refused = (reason: DocumentFileRefusal): string => {
      switch (reason) {
        case DocumentFileRefusal.EMPTY:
          return t("fileRefusal.empty");
        case DocumentFileRefusal.TOO_LARGE:
          return t("fileRefusal.tooLarge", { max });
        case DocumentFileRefusal.INVALID_NAME:
          return t("fileRefusal.name");
      }
    };

    const attachFailed = (problem: ProblemDetails, stage: EvidenceAttachStage): string => {
      switch (evidenceAttachProblemReason(problem, stage)) {
        case EvidenceAttachReason.ACCOUNT_GONE:
          return t("attachFailure.accountGone");
        case EvidenceAttachReason.UNAVAILABLE:
          return t("attachFailure.unavailable");
        case EvidenceAttachReason.RETENTION_MISMATCH:
          return t("attachFailure.retentionMismatch");
        case EvidenceAttachReason.ALREADY_ATTACHED:
          return t("attachFailure.alreadyAttached");
        case EvidenceAttachReason.ATTACHED_ELSEWHERE:
          return t("attachFailure.attachedElsewhere");
        case EvidenceAttachReason.READ_ONLY:
          return t("attachFailure.readOnly");
        case EvidenceAttachReason.EXPIRED:
          return t("attachFailure.expired");
        case EvidenceAttachReason.LENGTH_REQUIRED:
          return t("attachFailure.lengthRequired");
        case EvidenceAttachReason.SIZE_CHANGED:
          return t("attachFailure.sizeChanged");
        case EvidenceAttachReason.NAME_REFUSED:
          return t("attachFailure.nameRefused");
        case EvidenceAttachReason.INTERRUPTED:
          return t("attachFailure.interrupted");
        case EvidenceAttachReason.IN_PROGRESS:
          return t("attachFailure.inProgress");
        case EvidenceAttachReason.CLASH:
          return t("attachFailure.clash");
        case EvidenceAttachReason.OFFLINE:
          return t("attachFailure.offline");
        case EvidenceAttachReason.TIMED_OUT:
          return t("attachFailure.timedOut");
        case EvidenceAttachReason.SIZE_RANGE:
          return t("attachFailure.sizeRange", { max });
        case EvidenceAttachReason.THROTTLED: {
          const seconds = retryAfterSecondsOf(problem);
          return seconds === null
            ? t("attachFailure.throttled")
            : t("attachFailure.throttledFor", { seconds });
        }
        case EvidenceAttachReason.SIGNED_OUT:
          return t("attachFailure.signedOut");
        case EvidenceAttachReason.DENIED:
          return t("attachFailure.denied");
        case EvidenceAttachReason.NOT_UPLOADED:
          return t("attachFailure.notUploaded");
        case EvidenceAttachReason.NOT_ATTACHED:
          return t("attachFailure.notAttached");
      }
    };

    const afterFailure = (failure: EvidenceFailure): string => {
      const name = failure.fileName;
      const unknown = isEvidenceOutcomeUnknown(failure.problem, failure);
      if (failure.stage === EvidenceAttachStage.UPLOAD) {
        return unknown
          ? t("afterFailure.uploadUnknown", { name })
          : t("afterFailure.uploadLost", { name });
      }
      if (unknown) return t("afterFailure.attachUnknown", { name });
      return isEvidenceRetryable(failure.problem, failure)
        ? t("afterFailure.attachRepeatable", { name })
        : t("afterFailure.attachLost", { name });
    };

    const whyEraseFailed = (problem: ProblemDetails): string => {
      switch (documentEraseProblemReason(problem)) {
        case DocumentEraseReason.GONE:
          return t("eraseFailure.gone");
        case DocumentEraseReason.NOT_RECORDED:
          return t("eraseFailure.notRecorded");
        case DocumentEraseReason.MAY_COMPLETE:
          return t("eraseFailure.mayComplete");
        case DocumentEraseReason.SIGNED_OUT:
          return t("eraseFailure.signedOut");
        case DocumentEraseReason.DENIED:
          return t("eraseFailure.denied");
        case DocumentEraseReason.THROTTLED: {
          const seconds = retryAfterSecondsOf(problem);
          return seconds === null
            ? t("eraseFailure.throttled")
            : t("eraseFailure.throttledFor", { seconds });
        }
        case DocumentEraseReason.REFUSED:
          return t("eraseFailure.refused");
        case DocumentEraseReason.UNKNOWN:
          return t("eraseFailure.unknown");
      }
    };

    const eraseFailed = (problem: ProblemDetails): SurfaceWords => {
      const title = whyEraseFailed(problem);
      return UNKNOWN_ERASURES.has(documentEraseProblemReason(problem))
        ? { title, detail: null }
        : { title };
    };

    const eraseNotice = (problem: ProblemDetails): string =>
      UNKNOWN_ERASURES.has(documentEraseProblemReason(problem))
        ? t("erase.unknown")
        : t("erase.failed");

    return {
      states: {
        received: t("evidence.state.received"),
        scanning: t("evidence.state.scanning"),
        ready: t("evidence.state.ready"),
        quarantined: t("evidence.state.quarantined"),
        scan_failed: t("evidence.state.scanFailed"),
        erased: t("evidence.state.erased"),
      },
      kinds: {
        [EvidenceKind.OWNERSHIP_CERTIFICATE]: t("evidence.kind.ownershipCertificate"),
      },
      refused,
      attachFailed,
      afterFailure,
      eraseFailed,
      eraseNotice,
    };
  }, [t]);
}
