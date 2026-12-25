import type { Metadata } from "next";
import { getTranslations } from "next-intl/server";
import { Suspense } from "react";
import { Spinner } from "@/components/erpify";
import { TokenActionScreen } from "../_components/TokenActionScreen";
import { SurfaceLanguage } from "@/context/shared/i18n/infrastructure/ui/SurfaceLanguage";

export async function generateMetadata(): Promise<Metadata> {
  const t = await getTranslations("routes");
  return {
    title: t("acceptInvitation"),
  };
}

export default function AcceptInvitationPage() {
  // TokenActionScreen reads the invitation token via useSearchParams, which
  // Next 16 requires to sit under a Suspense boundary. AuthLayout (the (auth)
  // segment layout) supplies the centered card and the noindex robots tag.
  return (
    <SurfaceLanguage lang="en">
      <Suspense
        fallback={
          <div className="flex justify-center py-4" data-testid="accept-invitation-page__loading">
            <Spinner className="size-6" />
          </div>
        }
      >
        <TokenActionScreen />
      </Suspense>
    </SurfaceLanguage>
  );
}
