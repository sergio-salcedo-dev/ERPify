import { cva, type VariantProps } from "class-variance-authority";
import { cn } from "@/components/cn";

export type StatusBadgeVariant = "success" | "warning" | "danger" | "info" | "neutral";

/**
 * Dot-first anatomy: the label is always neutral (text-muted-foreground,
 * ≥4.5:1 over white and over the selected-row tint) and the hue lives only in
 * the 6px dot. The previous tinted-text-on-tinted-bg anatomy measured
 * 2.19–3.90:1 and failed WCAG 1.4.3; success/warning dots use the darkened
 * --erpify-status-dot-* fills to clear 1.4.11 (≥3:1).
 *
 * The wrapper is a `<span>`, and that is load-bearing: `<output>` maps to role `status` in
 * HTML-AAM, so it IS a polite live region, and one badge per row means a table of N rows
 * declaring N live regions that announce nothing and compete with the regions that do. A badge
 * that changes status in place — a health row's, a user's after an admin edit — relies on a live
 * region living elsewhere instead: the health page's roll-call `detail`, or the toast the
 * mutation fires on success. The badge itself is deliberately not one, so a new single/few-badge
 * in-place-update usage gets no announcement for free and needs to add its own. `jsx-a11y` has no
 * rule for any of this — the wiring in `eslint.config.mjs` does not see it — so the gate is
 * `tests/live-region-surfaces.test.ts`, which refuses a new `<output>` outside its registry.
 */
export const statusDotVariants = cva("size-1.5 flex-none rounded-full", {
  variants: {
    variant: {
      success: "bg-status-dot-success",
      warning: "bg-status-dot-warning",
      danger: "bg-danger",
      info: "bg-brand",
      neutral: "bg-text-subtle",
    },
  },
  defaultVariants: {
    variant: "neutral",
  },
});

interface StatusBadgeProps extends VariantProps<typeof statusDotVariants> {
  variant: StatusBadgeVariant;
  label: string;
  /** The language of `label` where it is not the page's, e.g. a raw token from the API. */
  lang?: string;
  className?: string;
  /** Optional test id passthrough (never hardcode in shared components). */
  testId?: string;
}

export function StatusBadge({
  variant,
  label,
  lang,
  className,
  testId,
}: Readonly<StatusBadgeProps>) {
  return (
    <span
      className={cn(
        "status-badge bg-muted text-muted-foreground inline-flex h-5 items-center gap-1.5 rounded-full px-2 text-2xs font-medium",
        className,
      )}
      lang={lang}
      data-testid={testId}
    >
      <span className={statusDotVariants({ variant })} aria-hidden="true" />
      {label}
    </span>
  );
}
