"use client";

import { type ReactElement } from "react";
import { useTranslations } from "next-intl";
import Link from "next/link";
import { useRouter } from "next/navigation";
import { container } from "@/context/shared/dependency-injection/infrastructure/Container";
import { DeleteBank } from "@/context/backoffice/bank/application/DeleteBank";
import type { ProblemDetails } from "@/context/shared/error/domain/ProblemDetails";
import { DeleteResourceButton, SLOT, SlottedMessage } from "@/components/erpify";
import { buttonVariants } from "@/components/ui/button-variants";
import { cn } from "@/components/cn";
import { useNumberFormatter } from "@/context/shared/number-formatter/infrastructure/useNumberFormatter";
import { safeHref } from "@/context/shared/navigation/domain/safeHref";
import { bankRoutes } from "../_lib/bankRoutes";

interface DeleteBankButtonProps {
  id: string;
  name: string;
  /**
   * Associated-account count for this bank (the read-model signal surfaced on
   * the list/detail). When `> 0` the destructive confirmation is replaced by a
   * neutral guard that points at the accounts surface and never issues the
   * `DELETE` — an optimistic UX guard; the backend stays the authoritative
   * guard (a stale `0` that races a `409 bank-in-use` is recovered upstream).
   */
  accountCount: number;
  /** When provided, runs after a successful delete instead of redirecting to the list. */
  onDeleted?: (id: string) => void;
  /**
   * Runs when the delete fails. The dialog closes itself and the owner surfaces
   * the problem in a persistent `<MutationError>` anchored to the mutation's
   * origin — errors never render inside the dialog (UX contract 2026-06-04).
   */
  onError: (problem: ProblemDetails) => void;
  /** Custom trigger; defaults to a destructive button with a Trash icon. */
  trigger?: ReactElement;
  triggerTestId?: string;
  /**
   * Controlled open state. When provided, the dialog is parent-controlled and
   * renders NO trigger of its own — used by the per-row `⋯` actions menu, where
   * a menu item (not a button) opens the confirmation. Omit for the standalone
   * uncontrolled button (detail page).
   */
  open?: boolean;
  onOpenChange?: (open: boolean) => void;
}

export function DeleteBankButton({
  id,
  name,
  accountCount,
  onDeleted,
  onError,
  trigger,
  triggerTestId = "banks-detail__delete-button",
  open,
  onOpenChange,
}: Readonly<DeleteBankButtonProps>) {
  const t = useTranslations("banks");
  const router = useRouter();
  const numbers = useNumberFormatter();

  return (
    <DeleteResourceButton
      id={id}
      resourceLabel={name}
      entityNoun={t("noun.one")}
      testIdPrefix="banks-detail"
      onConfirmDelete={(bankId) => container.get<DeleteBank>("BackOfficeDeleteBank").run(bankId)}
      onDeleted={onDeleted}
      onSuccess={() => {
        router.push(bankRoutes.list);
        router.refresh();
      }}
      onError={onError}
      trigger={trigger}
      triggerTestId={triggerTestId}
      open={open}
      onOpenChange={onOpenChange}
      guard={{
        active: accountCount > 0,
        title: t("guard.title"),
        description: (
          <SlottedMessage
            message={t("guard.description", {
              name: SLOT,
              count: accountCount,
              total: numbers.formatNumber(accountCount),
            })}
          >
            <span className="font-semibold">{name}</span>
          </SlottedMessage>
        ),
        action: (
          <Link
            href={safeHref(bankRoutes.accounts(id))}
            className={cn(buttonVariants({ size: "sm" }))}
            data-icon="inline-start"
            data-testid="banks-detail__delete-guard-view-accounts"
            aria-label={t("accounts.view")}
            title={t("accounts.viewOf", { name })}
          >
            {t("accounts.view")}
          </Link>
        ),
      }}
    />
  );
}
