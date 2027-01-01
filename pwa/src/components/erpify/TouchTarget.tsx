import type { ReactNode } from "react";
import { cn } from "@/components/cn";

/**
 * The area around a 16px checkbox or radio that ticks it, 44px on coarse pointers. In a list the rest of the row
 * opens the record, so a tap that just misses the box would leave the page. The negative margin gives back the room
 * the larger area takes, and the control brings its own name.
 * In a card or a stacked row, `className="relative z-10"` lifts the area above the link and the text beside it.
 */
export function TouchTarget({
  className,
  children,
}: Readonly<{ className?: string; children: ReactNode }>) {
  return (
    <label
      className={cn(
        "touch-target inline-flex flex-none cursor-pointer items-center justify-center any-pointer-coarse:-m-3.5 any-pointer-coarse:size-11",
        className,
      )}
    >
      {children}
    </label>
  );
}
