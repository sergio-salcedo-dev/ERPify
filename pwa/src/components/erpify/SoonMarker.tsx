"use client";

import { useTranslations } from "next-intl";
import { cn } from "@/components/cn";

/**
 * Marks an entry that leads to a module not built yet. Text, not an icon or a tint. The visible pill is
 * short for the sighted scan; the accessible name carries the full phrase, so a screen reader hears
 * "Invoicing, coming soon" before choosing to go there. The comma in the message is load-bearing: adjacent
 * spans are concatenated into the name with their edge whitespace trimmed, so a leading space would yield
 * "Invoicingcoming soon".
 */
export function SoonMarker({ className }: Readonly<{ className?: string }>) {
  const t = useTranslations("components");
  return (
    <>
      <span
        className={cn(
          "border-border text-muted-foreground ml-auto shrink-0 rounded border px-1 text-2xs leading-4 font-medium",
          className,
        )}
        aria-hidden="true"
      >
        {t("soon.pill")}
      </span>
      <span className="sr-only">{t("soon.suffix")}</span>
    </>
  );
}
