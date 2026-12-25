"use client";

import { useState } from "react";
import Link from "next/link";
import { useParams, useSearchParams } from "next/navigation";
import { useTranslations } from "next-intl";
import { ChevronLeft, ChevronRight, RefreshCw } from "lucide-react";
import { ImageDisplay, type ImageState } from "@/components/erpify";
import { Button } from "@/components/ui/button";
import { buttonVariants } from "@/components/ui/button-variants";
import { cn } from "@/components/cn";
import {
  documentPreviewPagePath,
  documentPreviewUrl,
  LAST_PREVIEW_PAGE,
  previewPageOf,
} from "@/context/shared/documents/infrastructure/documentPreviewUrl";

/**
 * One page of a filed document as an image. Mounted only by the `document.download` gate, which
 * suppresses the request; the API authorizes it.
 *
 * The image is read by the browser straight from the audited preview route (the session cookie
 * rides the request), so every visit to this page is one recorded view and the first one renders
 * the page. An `<img>` does not say why it failed, so one message covers a document that has no
 * preview, a page past the last one and a renderer that is busy, and its button asks once more.
 */
export function DocumentPreviewView() {
  const t = useTranslations("documents");
  const routes = useTranslations("routes");
  const { id } = useParams<{ id: string }>();
  const page = previewPageOf(useSearchParams().get("page"));
  const [attempt, setAttempt] = useState(0);
  const [state, setState] = useState<ImageState>("loading");

  const base = documentPreviewUrl(id, page);
  // A retry changes the URL: the browser asks again, and the image's remembered failure is another URL's.
  const src = base === null || attempt === 0 ? base : `${base}?attempt=${attempt}`;
  const previous = page > 1 ? documentPreviewPagePath(id, page - 1) : null;
  const next =
    page < LAST_PREVIEW_PAGE && state === "loaded" ? documentPreviewPagePath(id, page + 1) : null;
  const unavailable = state === "placeholder";

  return (
    <section
      className="document-preview mx-auto flex w-full max-w-3xl flex-col gap-4"
      data-testid="document-preview"
    >
      <header className="flex flex-wrap items-center justify-between gap-3">
        <h1 className="text-foreground text-xl font-semibold tracking-tight">
          {routes("documentPreview")}
        </h1>
        <nav className="flex items-center gap-2" aria-label={t("preview.pages")}>
          {previous === null ? null : (
            <Link
              href={previous}
              className={cn(buttonVariants({ variant: "outline", size: "sm" }))}
              data-testid="document-preview__previous"
            >
              <ChevronLeft className="size-3.5" aria-hidden="true" />
              {t("preview.previous")}
            </Link>
          )}
          <span
            className="text-muted-foreground text-sm tabular-nums"
            data-testid="document-preview__page"
          >
            {t("preview.page", { page })}
          </span>
          {next === null ? null : (
            <Link
              href={next}
              className={cn(buttonVariants({ variant: "outline", size: "sm" }))}
              data-testid="document-preview__next"
            >
              {t("preview.next")}
              <ChevronRight className="size-3.5" aria-hidden="true" />
            </Link>
          )}
        </nav>
      </header>

      {unavailable ? (
        <div
          role="status"
          className="border-border bg-muted/40 flex flex-col items-start gap-3 rounded-lg border p-4"
          data-testid="document-preview__unavailable"
        >
          <p className="text-foreground text-sm">{t("preview.unavailable")}</p>
          <Button
            type="button"
            variant="outline"
            size="sm"
            onClick={() => setAttempt((current) => current + 1)}
            data-testid="document-preview__retry"
          >
            <RefreshCw className="size-3.5" aria-hidden="true" />
            {t("preview.retry")}
          </Button>
        </div>
      ) : null}

      <ImageDisplay
        src={src}
        alt={t("preview.image", { page })}
        className={cn(
          "border-border aspect-[210/297] size-auto w-full rounded-md border [&>img]:object-contain",
          unavailable ? "hidden" : null,
        )}
        testId="document-preview__page-image"
        onStateChange={setState}
      />
    </section>
  );
}
