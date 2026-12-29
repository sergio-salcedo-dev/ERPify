import type { Metadata } from "next";
import { Suspense } from "react";
import { getTranslations } from "next-intl/server";
import { Spinner } from "@/components/erpify";
import { ChooseOrganization } from "../_components/ChooseOrganization";

export async function generateMetadata(): Promise<Metadata> {
  const t = await getTranslations("routes");
  return {
    title: t("chooseOrganization"),
  };
}

export default function ChooseOrganizationPage() {
  // The question reads where to go on from the query, which Next requires to sit under a Suspense boundary.
  return (
    <Suspense
      fallback={
        <div className="flex justify-center py-4" data-testid="choose-organization-page__loading">
          <Spinner className="size-6" />
        </div>
      }
    >
      <ChooseOrganization />
    </Suspense>
  );
}
