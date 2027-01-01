"use client";

import { useEffect, useRef, useState } from "react";
import Link from "next/link";
import { useParams, useSearchParams } from "next/navigation";
import { useTranslations } from "next-intl";
import { ChevronLeft, ChevronRight, RefreshCw } from "lucide-react";
import { ImageDisplay, Spinner, type ImageState } from "@/components/erpify";
import { Button } from "@/components/ui/button";
import { buttonVariants } from "@/components/ui/button-variants";
import { cn } from "@/components/cn";
import {
  documentPreviewPagePath,
  documentPreviewUrl,
  LAST_PREVIEW_PAGE,
  previewPageOf,
} from "@/context/shared/documents/infrastructure/documentPreviewUrl";

/** How long a page may take before the wait is worth words: one rendered before arrives well within it. */
const SLOW_AFTER_MS = 1000;

/** Whether `src` has been loading for longer than {@link SLOW_AFTER_MS}. */
function useSlowLoad(src: string | null, loading: boolean): boolean {
  const [slowSrc, setSlowSrc] = useState<string | null>(null);
  useEffect(() => {
    if (!loading) return;
    const timer = setTimeout(() => setSlowSrc(src), SLOW_AFTER_MS);
    return () => {
      clearTimeout(timer);
      // Or a page that was slow once would be called slow the moment it is asked for again.
      setSlowSrc(null);
    };
  }, [loading, src]);
  return loading && slowSrc === src;
}

/**
 * One page of a filed document as an image. Mounted only by the `document.download` gate, which
 * suppresses the request; the API authorizes it.
 *
 * The image is read by the browser straight from the audited preview route (the session cookie
 * rides the request), so every visit to this page is one recorded view and the first one renders
 * the page. An `<img>` does not say why it failed, so one message covers a document that has no
 * preview, a page past the last one and a renderer that is busy, and its button asks once more.
 *
 * The live region is mounted before it has anything to say, because one inserted with its text is
 * not reliably announced; and the button stays while it asks again, so the focus is not dropped.
 */
export function DocumentPreviewView() {
  const t = useTranslations("documents");
  const routes = useTranslations("routes");
  const { id } = useParams<{ id: string }>();
  const page = previewPageOf(useSearchParams().get("page"));
  // Counted for one page: going to another starts again.
  const [retry, setRetry] = useState<{ base: string | null; attempt: number }>({
    base: null,
    attempt: 0,
  });
  const [state, setState] = useState<ImageState>("loading");

  const base = documentPreviewUrl(id, page);
  const attempt = retry.base === base ? retry.attempt : 0;
  // A retry changes the URL: the browser asks again, and the image's remembered failure is another URL's.
  const src = base === null || attempt === 0 ? base : `${base}?attempt=${attempt}`;
  const previous = page > 1 ? documentPreviewPagePath(id, page - 1) : null;
  const next =
    page < LAST_PREVIEW_PAGE && state === "loaded" ? documentPreviewPagePath(id, page + 1) : null;
  const unavailable = state === "placeholder";
  const retrying = attempt > 0 && state === "loading";
  const noticed = unavailable || retrying;
  const isSlow = useSlowLoad(src, state === "loading");
  const wait = isSlow ? t("preview.preparing", { page }) : null;

  const titleRef = useRef<HTMLHeadingElement>(null);
  const retryHadFocus = useRef(false);
  useEffect(() => {
    if (noticed || !retryHadFocus.current) return;
    retryHadFocus.current = false;
    titleRef.current?.focus();
  }, [noticed]);

  return (
    <section
      className="document-preview mx-auto flex w-full max-w-3xl flex-col gap-4"
      data-testid="document-preview"
    >
      <header className="flex flex-wrap items-center justify-between gap-3">
        <h1
          ref={titleRef}
          tabIndex={-1}
          className="text-foreground text-xl font-semibold tracking-tight"
        >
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

      <div
        className={
          noticed
            ? "border-border bg-muted/40 flex flex-col items-start gap-3 rounded-lg border p-4"
            : "sr-only"
        }
        data-testid={noticed ? "document-preview__unavailable" : undefined}
      >
        <output className="text-foreground text-sm">
          {unavailable ? t("preview.unavailable") : wait}
        </output>
        {noticed ? (
          <Button
            type="button"
            variant="outline"
            size="sm"
            className="aria-disabled:opacity-50"
            aria-disabled={retrying}
            onFocus={() => (retryHadFocus.current = true)}
            onBlur={() => (retryHadFocus.current = false)}
            onClick={() => {
              if (!retrying) setRetry({ base, attempt: attempt + 1 });
            }}
            data-testid="document-preview__retry"
          >
            <RefreshCw className="size-3.5" aria-hidden="true" />
            {t("preview.retry")}
          </Button>
        ) : null}
      </div>

      <ImageDisplay
        src={src}
        alt={t("preview.image", { page })}
        placeholder={
          // The notice above says it while it is on screen. Here it goes at the top of the page, because the middle
          // of a sheet is below the fold of a phone on its side.
          wait === null || noticed ? undefined : (
            <span className="flex items-center gap-2 self-start pt-8 text-sm">
              <Spinner />
              {wait}
            </span>
          )
        }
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
