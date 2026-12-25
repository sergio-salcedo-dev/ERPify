import type { Metadata } from "next";
import { useTranslations } from "next-intl";
import { getTranslations } from "next-intl/server";
import { Hourglass } from "lucide-react";
import { ErrorActions, ErrorScreen } from "@/context/shared/error/infrastructure/ui";
import { IconTone } from "@/context/shared/error/domain/IconTone";

export async function generateMetadata(): Promise<Metadata> {
  const t = await getTranslations("routes");
  return {
    title: t("rateLimited.title"),
    description: t("rateLimited.description"),
  };
}

export default function RateLimitedPage() {
  const copy = useTranslations("errors");
  return (
    <ErrorScreen
      testIdPrefix="rate-limited"
      status={copy("rateLimited.status")}
      title={copy("rateLimited.title")}
      description={copy("rateLimited.description")}
      icon={Hourglass}
      iconTone={IconTone.WARNING}
      actions={<ErrorActions />}
    />
  );
}
