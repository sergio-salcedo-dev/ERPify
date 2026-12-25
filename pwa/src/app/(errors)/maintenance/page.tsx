import type { Metadata } from "next";
import { useTranslations } from "next-intl";
import { getTranslations } from "next-intl/server";
import { CloudOff } from "lucide-react";
import { ErrorActions, ErrorScreen } from "@/context/shared/error/infrastructure/ui";
import { IconTone } from "@/context/shared/error/domain/IconTone";
import { RetryAfterOutageButton } from "./_components/RetryAfterOutageButton";

export async function generateMetadata(): Promise<Metadata> {
  const t = await getTranslations("routes");
  return {
    title: t("maintenance.title"),
    description: t("maintenance.description"),
  };
}

/**
 * Where the auth guard sends a visitor when the server cannot tell whether they are signed in
 * (a 502/503/504 from `/me`). That is usually an unplanned outage rather than a planned window,
 * so the copy promises nothing about when it ends, and the retry returns to the interrupted
 * route carried in `?next=`.
 */
export default function MaintenancePage() {
  const copy = useTranslations("errors");
  return (
    <ErrorScreen
      testIdPrefix="maintenance"
      status={copy("maintenance.status")}
      title={copy("maintenance.title")}
      description={copy("maintenance.description")}
      icon={CloudOff}
      iconTone={IconTone.WARNING}
      actions={
        <>
          <RetryAfterOutageButton />
          <ErrorActions primaryVariant="outline" />
        </>
      }
    />
  );
}
