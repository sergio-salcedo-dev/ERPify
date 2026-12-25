import type { Metadata } from "next";
import { useTranslations } from "next-intl";
import { getTranslations } from "next-intl/server";
import { WifiOff } from "lucide-react";
import { ErrorActions, ErrorScreen } from "@/context/shared/error/infrastructure/ui";
import { IconTone } from "@/context/shared/error/domain/IconTone";

export async function generateMetadata(): Promise<Metadata> {
  const t = await getTranslations("routes");
  return {
    title: t("offline.title"),
    description: t("offline.description"),
  };
}

export default function OfflinePage() {
  const copy = useTranslations("errors");
  return (
    <ErrorScreen
      testIdPrefix="offline"
      status={copy("offline.status")}
      title={copy("offline.title")}
      description={copy("offline.description")}
      icon={WifiOff}
      iconTone={IconTone.MUTED}
      actions={<ErrorActions />}
    />
  );
}
