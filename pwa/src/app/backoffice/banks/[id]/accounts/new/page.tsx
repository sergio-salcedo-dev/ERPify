import type { Metadata } from "next";
import { getTranslations } from "next-intl/server";
import Link from "next/link";
import { ChevronLeft } from "lucide-react";
import { PersistenceAction } from "@/context/shared/view-state/domain/ViewState";
import { safeHref } from "@/context/shared/navigation/domain/safeHref";
import { bankAccountRoutes } from "../_lib/bankAccountRoutes";
import { BankAccountForm } from "../_components/BankAccountForm";

// Next's route announcer reads `document.title` and speaks only when it changes, so a route
// inheriting the root title arrives unnamed for assistive technology.
export async function generateMetadata(): Promise<Metadata> {
  const routes = await getTranslations("routes");
  return {
    title: routes("newAccount"),
  };
}

export default async function NewBankAccountPage({
  params,
}: Readonly<{ params: Promise<{ id: string }> }>) {
  const { id: bankId } = await params;
  const t = await getTranslations("bankAccounts");
  const routes = await getTranslations("routes");

  return (
    <div
      className="bank-accounts-new mx-auto w-full max-w-screen-md space-y-4 sm:space-y-6"
      data-testid="bank-accounts-new"
    >
      <header
        className="bank-accounts-new__header space-y-2"
        data-testid="bank-accounts-new__header"
      >
        <Link
          href={safeHref(bankAccountRoutes.list(bankId))}
          className="text-muted-foreground hover:text-foreground inline-flex items-center gap-1 any-pointer-coarse:min-h-11 text-xs"
          aria-label={t("form.back")}
          title={t("form.back")}
          data-testid="bank-accounts-new__back-link"
        >
          <ChevronLeft className="size-3" aria-hidden="true" />
          {t("form.back")}
        </Link>
        <h1
          className="text-foreground text-xl font-semibold tracking-tight sm:text-2xl"
          data-testid="bank-accounts-new__title"
        >
          {routes("newAccount")}
        </h1>
        <p className="text-muted-foreground text-sm" data-testid="bank-accounts-new__subtitle">
          {t("form.newSubtitle")}
        </p>
      </header>

      <BankAccountForm mode={PersistenceAction.CREATING} bankId={bankId} />
    </div>
  );
}
