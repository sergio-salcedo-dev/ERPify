"use client";

import { useTranslations } from "next-intl";
import { Button } from "@/components/ui/button";

/** Beside a failure that the detail on screen may not show: reads the user again. */
export function ReloadUserButton({
  onReload,
  testId,
}: Readonly<{ onReload: () => void; testId: string }>) {
  const t = useTranslations("users");
  return (
    <Button
      type="button"
      variant="outline"
      size="sm"
      onClick={onReload}
      aria-label={t("detail.reloadLabel")}
      title={t("detail.reloadLabel")}
      data-testid={testId}
    >
      {t("detail.reload")}
    </Button>
  );
}
