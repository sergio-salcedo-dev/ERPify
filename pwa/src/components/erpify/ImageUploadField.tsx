"use client";

import { useMemo, useRef, useState, type ChangeEvent, type ReactNode } from "react";
import { ImagePlus, Trash2 } from "lucide-react";
import { Button } from "@/components/ui/button";
import { cn } from "@/components/cn";
import type { ProblemDetails } from "@/context/shared/error/domain/ProblemDetails";
import { NETWORK_ERROR, REQUEST_TIMEOUT } from "@/context/shared/http-client/domain/HttpClient";
import { HttpError } from "@/context/shared/http-client/domain/HttpError";
import { useSurfaceLocale } from "@/context/shared/i18n/infrastructure/ui/surfaceLocale";
import { useSurfaceTranslations } from "@/context/shared/i18n/infrastructure/ui/useSurfaceTranslations";
import {
  checkImageFile,
  type ImageFileRefusal,
} from "@/context/shared/images/domain/checkImageFile";
import { ImageAction } from "@/context/shared/images/domain/imageProblemReason";
import {
  IMAGE_ACCEPT_ATTRIBUTE,
  MAX_IMAGE_MEGABYTES,
} from "@/context/shared/images/domain/imageLimits";
import { uuidV7 } from "@/context/shared/uuid/infrastructure/uuidV7";
import { ImageDisplay, type ImageState } from "./ImageDisplay";
import { announce } from "./liveAnnouncer";
import { MutationError } from "./MutationError";
import { Spinner } from "./Spinner";
import { useImageCopy } from "./useImageCopy";

interface ImageUploadFieldProps {
  /**
   * The id the owner holds now, or `null`/`undefined` when it holds none. With `src` it is only the
   * presence flag that switches between "Upload" and "Replace" and shows the remove action.
   */
  imageId: string | null | undefined;
  /** The URL the preview reads, for an owner served by its own route; see `ImageDisplay`. */
  src?: string | null;
  /** Shown in the preview when there is no image or it did not load. */
  placeholder?: ReactNode;
  /** Called when the preview moves between loading, loaded and placeholder. */
  onPreviewStateChange?: (state: ImageState) => void;
  /** Called with the new id after a set or replace, and with `null` after a removal. */
  onImageChange: (imageId: string | null) => void;
  /** Writes the file as the owner's image and resolves with the id the owner now holds. */
  onUpload: (file: File) => Promise<{ readonly imageId: string }>;
  /** Removes the owner's image. */
  onRemove: () => Promise<void>;
  /** The owner's image by name, e.g. "Bank logo" — the accessible name of the picker and preview. */
  label: string;
  /** Disables every action, e.g. when the caller may read the image but not change it. */
  disabled?: boolean;
  className?: string;
  /** Consumer-owned test id prefix; derives `__preview`, `__pick`, `__input`, `__remove`, … */
  testIdPrefix: string;
}

/** What a failed attempt keeps, so a retry repeats exactly it. */
type Attempt = { readonly kind: "upload"; readonly file: File } | { readonly kind: "remove" };

interface Failure {
  readonly problem: ProblemDetails;
  readonly attempt: Attempt;
}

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

/** The two outcomes where the request may or may not have reached the server. */
function outcomeIsUnknown(problem: ProblemDetails): boolean {
  return problem.type === NETWORK_ERROR || problem.type === REQUEST_TIMEOUT;
}

/** The failure as the field words it, rebuilt only when the failure or the language changes. */
function useFailureProblem(failure: Failure | null): ProblemDetails | null {
  const t = useSurfaceTranslations("components");
  const copy = useImageCopy();

  // Stable per failure: MutationError re-focuses its container whenever `problem` changes identity,
  // so a fresh object on every render would pull focus back on any unrelated re-render.
  return useMemo(() => {
    if (failure === null) return null;
    const { problem, attempt } = failure;
    const unknown = outcomeIsUnknown(problem);
    if (attempt.kind === "remove") {
      return {
        ...problem,
        title: copy.problem(problem, ImageAction.REMOVE),
        detail: unknown ? t("image.failure.removeUnknown") : t("image.failure.remove"),
      };
    }
    const file = attempt.file.name;
    return {
      ...problem,
      title: copy.problem(problem, ImageAction.SAVE),
      detail: unknown
        ? t("image.failure.uploadUnknown", { file })
        : t("image.failure.upload", { file }),
    };
  }, [failure, copy, t]);
}

/**
 * The upload control of an owner's single image: the current image, a picker, and a remove when
 * one is held.
 *
 * It owns the interaction and not the transport: it receives async callbacks, because no
 * `components/erpify` piece reaches the container. A file is checked before any byte is sent
 * (empty, outside the allowlist, over the cap) and a refusal is an inline message with the field
 * still usable. A server refusal is a persistent `<MutationError>` worded by the problem's
 * `type`, naming the file kept, with a retry. A second pick while one is in flight is
 * ignored and the control reads busy.
 */
export function ImageUploadField({
  imageId,
  src,
  placeholder,
  onPreviewStateChange,
  onImageChange,
  onUpload,
  onRemove,
  label,
  disabled = false,
  className,
  testIdPrefix,
}: Readonly<ImageUploadFieldProps>) {
  const t = useSurfaceTranslations("components");
  const copy = useImageCopy();
  const locale = useSurfaceLocale();
  const inputRef = useRef<HTMLInputElement>(null);
  const inFlight = useRef(false);
  const [busy, setBusy] = useState<"upload" | "remove" | null>(null);
  const [refusal, setRefusal] = useState<ImageFileRefusal | null>(null);
  const [failure, setFailure] = useState<Failure | null>(null);

  const failureProblem = useFailureProblem(failure);
  const name = label.toLowerCase();

  const holdsImage = typeof imageId === "string" && imageId !== "";

  async function run(attempt: Attempt): Promise<void> {
    if (inFlight.current) return;
    inFlight.current = true;
    setBusy(attempt.kind);
    setRefusal(null);
    setFailure(null);
    try {
      if (attempt.kind === "upload") {
        const uploaded = await onUpload(attempt.file);
        onImageChange(uploaded.imageId);
        announce(t("image.saved", { name: label }));
      } else {
        await onRemove();
        onImageChange(null);
        announce(t("image.removed", { name: label }));
      }
    } catch (error) {
      setFailure({ problem: asProblem(error), attempt });
    } finally {
      inFlight.current = false;
      setBusy(null);
    }
  }

  function handlePick(event: ChangeEvent<HTMLInputElement>): void {
    const file = event.target.files?.[0];
    // Cleared so picking the same file again after a failure raises `change` once more.
    event.target.value = "";
    if (!file || inFlight.current) return;
    const check = checkImageFile(file);
    if (!check.ok) {
      setFailure(null);
      setRefusal(check.reason);
      return;
    }
    void run({ kind: "upload", file });
  }

  const inactive = disabled || busy !== null;

  return (
    <div
      className={cn("image-upload-field flex flex-col gap-3", className)}
      data-testid={testIdPrefix}
      aria-busy={busy !== null}
    >
      <div className="image-upload-field__row flex flex-wrap items-center gap-3">
        <ImageDisplay
          imageId={imageId}
          src={src}
          placeholder={placeholder}
          onStateChange={onPreviewStateChange}
          alt={label}
          className="size-16"
          testId={`${testIdPrefix}__preview`}
        />
        <input
          ref={inputRef}
          type="file"
          accept={IMAGE_ACCEPT_ATTRIBUTE}
          hidden
          disabled={inactive}
          onChange={handlePick}
          data-testid={`${testIdPrefix}__input`}
        />
        <Button
          type="button"
          variant="outline"
          size="sm"
          disabled={inactive}
          aria-label={holdsImage ? t("image.replace") : t("image.upload")}
          title={holdsImage ? t("image.replaceNamed", { name }) : t("image.uploadNamed", { name })}
          onClick={() => inputRef.current?.click()}
          data-testid={`${testIdPrefix}__pick`}
        >
          {busy === "upload" ? <Spinner /> : <ImagePlus className="size-4" aria-hidden="true" />}
          {holdsImage ? t("image.replaceNamed", { name }) : t("image.uploadNamed", { name })}
        </Button>
        {holdsImage ? (
          <Button
            type="button"
            variant="ghost"
            size="sm"
            disabled={inactive}
            aria-label={t("image.remove")}
            title={t("image.removeNamed", { name })}
            onClick={() => void run({ kind: "remove" })}
            data-testid={`${testIdPrefix}__remove`}
          >
            {busy === "remove" ? <Spinner /> : <Trash2 className="size-4" aria-hidden="true" />}
            {t("image.removeNamed", { name })}
          </Button>
        ) : null}
        {busy !== null ? (
          <span className="text-muted-foreground text-sm" data-testid={`${testIdPrefix}__busy`}>
            {busy === "upload" ? t("image.uploading") : t("image.removing")}
          </span>
        ) : null}
      </div>
      <p className="text-muted-foreground text-xs">
        {t("image.formats", { megabytes: MAX_IMAGE_MEGABYTES })}
      </p>
      {refusal === null ? null : (
        <p
          role="alert"
          className="text-destructive text-sm"
          data-testid={`${testIdPrefix}__refusal`}
        >
          {copy.refusal(refusal)}
        </p>
      )}
      {failure === null || failureProblem === null ? null : (
        <MutationError
          problem={failureProblem}
          problemLang={locale}
          onDismiss={() => setFailure(null)}
          action={
            <Button
              type="button"
              variant="outline"
              size="sm"
              disabled={inactive}
              aria-label={t("image.retry")}
              title={t("image.retryHint", { name })}
              onClick={() => void run(failure.attempt)}
              data-testid={`${testIdPrefix}__retry`}
            >
              {t("image.retry")}
            </Button>
          }
          testId={`${testIdPrefix}__error`}
        />
      )}
    </div>
  );
}
