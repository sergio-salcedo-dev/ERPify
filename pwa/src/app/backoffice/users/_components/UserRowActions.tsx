"use client";

import { type RefObject, useRef, useState } from "react";
import { useTranslations } from "next-intl";
import { MailX, MoreHorizontal, Send } from "lucide-react";
import { CopyButton } from "@/components/erpify";
import { Button } from "@/components/ui/button";
import {
  DropdownMenu,
  DropdownMenuContent,
  DropdownMenuItem,
  DropdownMenuTrigger,
} from "@/components/ui/dropdown-menu";
import { cn } from "@/components/cn";
import { UserStatus } from "@/context/shared/access/domain/UserStatus";
import { Permission } from "@/context/shared/access/domain/Permission";
import { useCan } from "@/context/shared/access/application/useCan";
import type { OnInvitationActionFailed } from "../_lib/invitationActs";
import { ResendInvitationButton } from "./ResendInvitationButton";
import { RevokeInvitationButton } from "./RevokeInvitationButton";

type UserRowActionsSurface = "table" | "cards" | "stacked";
type UserRowActionsReveal = "row" | "card" | "none";

/**
 * Static class map per reveal scope — Tailwind cannot build variants from
 * template literals. Copy stays hidden at rest and reveals on hover or
 * keyboard focus (`:focus-visible`) within the enclosing row/card; coarse
 * pointers always see it.
 */
const REVEAL_CLASS: Record<UserRowActionsReveal, string> = {
  row: "flex items-center gap-0.5 opacity-0 transition-opacity group-hover/row:opacity-100 group-focus-visible/row:opacity-100 group-has-[:focus-visible]/row:opacity-100 motion-reduce:transition-none [@media(hover:none)]:opacity-100",
  card: "flex items-center gap-0.5 opacity-0 transition-opacity group-hover/card:opacity-100 group-focus-visible/card:opacity-100 group-has-[:focus-visible]/card:opacity-100 motion-reduce:transition-none [@media(hover:none)]:opacity-100",
  none: "flex items-center gap-0.5",
};

interface UserRowActionsProps {
  id: string;
  email: string;
  /** Status of the row — only an INVITED one is a pending invitation, to resend or withdraw. */
  status: UserStatus;
  /** Drives the testid prefix (`users-table__…` / `users-cards__…`). */
  surface: UserRowActionsSurface;
  /** Hover/focus reveal scope for the copy control. */
  reveal?: UserRowActionsReveal;
  /** Runs after a successful resend or revocation; the list re-reads the register. */
  onInvitationChanged: () => void;
  /** Failed resend or revocation → the list anchors the problem in its persistent error surface. */
  onInvitationActionFailed: OnInvitationActionFailed;
  /** Takes the focus after a revocation: the row it was confirmed on leaves the list. */
  focusOnRevoked: RefObject<HTMLElement | null>;
  className?: string;
}

/**
 * Per-row action cluster shared by the users table, cards and stacked list. Copying the id is the
 * non-destructive direct control; the consequential acts a row affords are on a still-pending invitation —
 * re-sending it with a fresh link, or withdrawing it — demoted into a `⋯` overflow menu so neither is ever a
 * mis-click away from Copy. Each menu item opens a parent-controlled confirmation dialog (a menu item cannot
 * itself be a dialog trigger without focus conflicts, hence the controlled-open handoff).
 *
 * The remaining capabilities of an identity (change status, change roles, GDPR erase) stay on the detail
 * surface: they need the whole record in view to be decided, which a row does not give. Revocation is the
 * exception because it is incident response — the register is where a wrong invitation is spotted — and
 * the resend sits beside it because the register is equally where a stalled one is.
 *
 * Each menu item renders only for an INVITED row whose session holds its own permission
 * (`users.resendInvitation`, `users.revokeInvitation`), and the menu only when one of them does. Both
 * conditions are rendering convenience: the API enforces each permission and answers 404 when nothing is
 * resendable or revocable, and that remains the only control. Neither needs client-side bookkeeping: the row of
 * a revoked invitation is absent from the re-read that follows.
 *
 * That absence is why a revocation hands the focus to its owner's `focusOnRevoked` and not to anything in this
 * cluster, which goes with the row and would leave a keyboard user at the top of the document. A resend keeps
 * the row, so its dialog returns the focus to the cluster, where the operator was acting.
 */
export function UserRowActions({
  id,
  email,
  status,
  surface,
  reveal = "none",
  onInvitationChanged,
  onInvitationActionFailed,
  focusOnRevoked,
  className,
}: Readonly<UserRowActionsProps>) {
  const t = useTranslations("users");
  const [revokeOpen, setRevokeOpen] = useState(false);
  const [resendOpen, setResendOpen] = useState(false);
  const clusterRef = useRef<HTMLDivElement>(null);
  const pending = status === UserStatus.INVITED;
  const revocable = useCan(Permission.USERS_REVOKE_INVITATION) && pending;
  const resendable = useCan(Permission.USERS_RESEND_INVITATION) && pending;
  const prefix = `users-${surface}`;

  return (
    <div
      ref={clusterRef}
      // Focus target, never a tab stop: the closing dialog aims here, and a real browser lands on the first
      // tabbable control inside — the container itself only catches the focus when there is none.
      //
      // `__rowactions-` and not `__row-actions-`: the latter is a prefix match away from the row's own
      // `__row-<id>`, so any `^=` selector over rows counts this element as a second row. Banks needs no
      // equivalent — its delete drops the row, so focus moves to a neighbour instead of staying in place.
      tabIndex={-1}
      className={cn("users-row-actions flex items-center gap-0.5 outline-none", className)}
      data-testid={`${prefix}__rowactions-${id}`}
    >
      <span className={cn("users-row-actions__reveal", REVEAL_CLASS[reveal])}>
        <CopyButton
          value={id}
          iconOnly
          size="icon-sm"
          label={t("copyId.label")}
          copiedLabel={t("copyId.copied")}
          errorLabel={t("copyId.failed")}
          title={t("copyId.rowHint", { email })}
          testId={`${prefix}__copy-${id}`}
        />
      </span>
      {revocable || resendable ? (
        <>
          <DropdownMenu>
            <DropdownMenuTrigger
              render={
                <Button
                  variant="ghost"
                  size="icon-sm"
                  aria-label={t("more.label")}
                  title={t("more.hint", { email })}
                  data-testid={`${prefix}__actions-${id}`}
                >
                  <MoreHorizontal className="size-3.5" aria-hidden="true" />
                  <span className="sr-only">{t("more.label")}</span>
                </Button>
              }
            />
            <DropdownMenuContent align="end" className="min-w-44">
              {resendable ? (
                <DropdownMenuItem
                  onClick={() => setResendOpen(true)}
                  data-testid={`${prefix}__resend-${id}`}
                >
                  <Send aria-hidden="true" />
                  {t("resend.action")}
                </DropdownMenuItem>
              ) : null}
              {revocable ? (
                <DropdownMenuItem
                  variant="destructive"
                  onClick={() => setRevokeOpen(true)}
                  data-testid={`${prefix}__revoke-${id}`}
                >
                  <MailX aria-hidden="true" />
                  {t("revoke.action")}
                </DropdownMenuItem>
              ) : null}
            </DropdownMenuContent>
          </DropdownMenu>
          {resendable ? (
            <ResendInvitationButton
              userId={id}
              email={email}
              open={resendOpen}
              onOpenChange={setResendOpen}
              onResent={onInvitationChanged}
              onError={(problem) => onInvitationActionFailed(problem, "resend")}
              focusOnResent={clusterRef}
            />
          ) : null}
          {revocable ? (
            <RevokeInvitationButton
              userId={id}
              email={email}
              open={revokeOpen}
              onOpenChange={setRevokeOpen}
              onRevoked={onInvitationChanged}
              onError={(problem) => onInvitationActionFailed(problem, "revoke")}
              focusOnRevoked={focusOnRevoked}
            />
          ) : null}
        </>
      ) : null}
    </div>
  );
}
