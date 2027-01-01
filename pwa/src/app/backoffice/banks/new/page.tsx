import type { Metadata } from "next";
import { getTranslations } from "next-intl/server";
import Link from "next/link";
import { ChevronLeft } from "lucide-react";
import { PersistenceAction } from "@/context/shared/view-state/domain/ViewState";
import { bankRoutes } from "../_lib/bankRoutes";
import { BankForm } from "../_components/BankForm";

// Next's route announcer reads `document.title` and speaks only when it changes, so a route
// inheriting the root title arrives silently for assistive technology. This is what announces
// the surface before the form takes the focus.
export async function generateMetadata(): Promise<Metadata> {
  const tRoutes = await getTranslations("routes");
  return {
    title: tRoutes("newBank"),
  };
}

export default async function NewBankPage() {
  const t = await getTranslations("banks");
  const tRoutes = await getTranslations("routes");
  return (
    <div
      className="banks-new mx-auto w-full max-w-screen-md space-y-4 sm:space-y-6"
      data-testid="banks-new"
    >
      <header className="banks-new__header space-y-2" data-testid="banks-new__header">
        <Link
          href={bankRoutes.list}
          className="text-muted-foreground hover:text-foreground inline-flex items-center gap-1 any-pointer-coarse:min-h-11 text-xs"
          aria-label={t("detail.back")}
          title={t("detail.back")}
          data-testid="banks-new__back-link"
        >
          <ChevronLeft className="size-3" aria-hidden="true" />
          {t("detail.back")}
        </Link>
        <h1
          className="text-foreground text-xl font-semibold tracking-tight sm:text-2xl"
          data-testid="banks-new__title"
        >
          {tRoutes("newBank")}
        </h1>
        <p className="text-muted-foreground text-sm" data-testid="banks-new__subtitle">
          {t("form.newSubtitle")}
        </p>
      </header>

      <BankForm mode={PersistenceAction.CREATING} />
    </div>
  );
}
