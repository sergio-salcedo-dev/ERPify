import type { ComponentProps } from "react";
import { SurfaceLanguage } from "@/context/shared/i18n/infrastructure/ui/SurfaceLanguage";
import { RecordHistory } from "./RecordHistory";

/** The history of a record for a page in the reader's language: its words and its dates are English. */
export function EnglishRecordHistory(props: Readonly<ComponentProps<typeof RecordHistory>>) {
  return (
    <SurfaceLanguage lang="en">
      <RecordHistory {...props} />
    </SurfaceLanguage>
  );
}
