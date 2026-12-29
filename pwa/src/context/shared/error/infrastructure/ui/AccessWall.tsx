"use client";

import { useEffect, useRef } from "react";
import Link from "next/link";
import { useTranslations } from "next-intl";
import { CircleCheck, CircleSlash, Link2Off, PauseCircle, type LucideIcon } from "lucide-react";
import { Routes } from "@/context/shared/routing/domain/Routes";
import { safeHref } from "@/context/shared/navigation/domain/safeHref";
import { Button } from "@/components/ui/button";
import { buttonVariants } from "@/components/ui/button-variants";
import { cn } from "@/components/cn";

export const AccessWallVariant = {
  SUSPENDED: "suspended",
  DEACTIVATED: "deactivated",
  ALREADY_MEMBER: "already-member",
  PASSWORD_SET_SUSPENDED: "password-set-suspended",
  INVALID_LINK: "invalid-link",
  INVALID_RESET_LINK: "invalid-reset-link",
} as const;
export type AccessWallVariant = (typeof AccessWallVariant)[keyof typeof AccessWallVariant];

interface AccessWallAction {
  /**
   * BEM element segment for the control's `data-testid`; the variant is
   * appended at render (`access-wall__<testId>--<variant>`), so an action can
   * be shared across variants.
   */
  testId: string;
  href: string;
  /** Visible text; doubles as the short, static accessible name. */
  label: string;
  title: string;
}

interface AccessWallCopy {
  icon: LucideIcon;
  /** Visible non-color channel for the state, paired with the icon. */
  status: string;
  title: string;
  description: string;
  /** Ordered action stack: the first is the primary CTA, the rest secondary. */
  actions: readonly AccessWallAction[];
}

const SIGN_IN_TEST_ID = "sign-in";

/**
 * Neutral, non-enumerating copy: a wall is not an error, so the tone stays muted and the
 * description never lists policy reasons.
 */
function useWallCopy(variant: AccessWallVariant): AccessWallCopy {
  const t = useTranslations("auth");

  const signIn: AccessWallAction = {
    testId: SIGN_IN_TEST_ID,
    href: Routes.LOGIN,
    label: t("wall.signIn"),
    title: t("wall.signInHint"),
  };

  switch (variant) {
    case AccessWallVariant.SUSPENDED:
      return {
        icon: PauseCircle,
        status: t("wall.suspended.status"),
        title: t("wall.suspended.title"),
        description: t("wall.suspended.body"),
        actions: [signIn],
      };
    // The password was replaced and the link spent, so the body says both: the credential is good, and it opens
    // nothing until an administrator restores the access.
    case AccessWallVariant.PASSWORD_SET_SUSPENDED:
      return {
        icon: PauseCircle,
        status: t("wall.suspended.status"),
        title: t("wall.passwordSetSuspended.title"),
        description: t("wall.passwordSetSuspended.body"),
        actions: [signIn],
      };
    case AccessWallVariant.DEACTIVATED:
      return {
        icon: CircleSlash,
        status: t("wall.deactivated.status"),
        title: t("wall.deactivated.title"),
        description: t("wall.deactivated.body"),
        actions: [signIn],
      };
    // An invitation accepted by somebody who joined by another way meanwhile: there is nothing left to accept.
    case AccessWallVariant.ALREADY_MEMBER:
      return {
        icon: CircleCheck,
        status: t("wall.alreadyMember.status"),
        title: t("wall.alreadyMember.title"),
        description: t("wall.alreadyMember.body"),
        actions: [signIn],
      };
    // No self-service "request invitation" route exists in this single-tenant,
    // invitation-first system — a new invitation is minted by an administrator. The
    // action points to the public landing (the entry point where a locked-out user
    // finds how to get access); the wall body directs them to their administrator.
    case AccessWallVariant.INVALID_LINK:
      return {
        icon: Link2Off,
        status: t("wall.invalidLink.status"),
        title: t("wall.invalidLink.title"),
        description: t("wall.invalidLink.invitation"),
        actions: [
          signIn,
          {
            testId: "request-invitation",
            href: Routes.HOME,
            label: t("wall.requestInvitation"),
            title: t("wall.requestInvitation"),
          },
        ],
      };
    // Same icon/status/title as INVALID_LINK on purpose: the opacity contract protects WHY the link
    // died (used/expired/unknown are one wall), not WHICH flow it belongs to — the URL already names
    // the flow. Only the exit differs: a reset link is self-service, an invitation is not.
    //
    // The second sentence covers the one reachable state in which this wall is the WRONG conclusion:
    // a reset the server applied whose 204 never arrived. The client reads that as a transport
    // failure, the retry meets a token already spent, and the user lands here believing nothing
    // happened — while the new credential is live and sign-in would work. It stays conditional and is
    // rendered for every dead-token reason alike, so it hints at a possibility without reporting
    // which one occurred; the opacity contract is about disclosing the cause, not about withholding
    // the exit from someone already locked out of it.
    //
    // The condition is on what the VISITOR did, not on what happened to the link, and that is
    // load-bearing rather than a wording preference: `ResetPasswordForm` renders this same variant
    // when the URL carries no `?token=` at all, so a mail client that broke the link lands someone
    // here who submitted nothing. "If this link was already used" leaves that person reading a claim
    // about a password they never set; "if you already set a new password with this link" is a
    // question they can answer on every path that reaches this wall.
    case AccessWallVariant.INVALID_RESET_LINK:
      return {
        icon: Link2Off,
        status: t("wall.invalidLink.status"),
        title: t("wall.invalidLink.title"),
        description: t("wall.invalidLink.reset"),
        actions: [
          signIn,
          {
            testId: "request-reset-link",
            href: Routes.FORGOT_PASSWORD,
            label: t("wall.requestLink"),
            title: t("wall.requestLinkHint"),
          },
        ],
      };
  }
}

interface AccessWallProps {
  variant: AccessWallVariant;
  /**
   * What "Sign in" does when the wall already stands on the sign-in route: a link to that route changes nothing
   * there, so the owner puts its form back instead. Without it the action links to the sign-in page.
   */
  onSignIn?: () => void;
}

/**
 * Card-content shown in place of a form when the API answers 403 for a suspended or
 * deactivated account on a path the person has proved themselves on (a reset or
 * invitation link, a recovery secret), on a login whose status changed between the
 * password check and the session mint, or when a link is no longer valid. It renders INSIDE the centered
 * `AuthLayout` card (not the full-screen `ErrorScreen`), so it carries no
 * header/logo of its own. The badge/icon tone is deliberately neutral
 * (`bg-muted`), never a danger tone — a wall reports account state, not an
 * error. Each variant declares its own action stack: the first action is the
 * filled primary CTA, any others render as secondary (outline).
 */
export function AccessWall({ variant, onSignIn }: Readonly<AccessWallProps>) {
  const headingRef = useRef<HTMLHeadingElement>(null);
  useEffect(() => {
    headingRef.current?.focus();
  }, []);

  const { icon: Icon, status, title, description, actions } = useWallCopy(variant);

  return (
    <div className="access-wall space-y-4 text-center" data-testid={`access-wall--${variant}`}>
      <div className="access-wall__icon-wrap bg-muted mx-auto flex size-12 items-center justify-center rounded-full">
        <Icon className="access-wall__icon text-muted-foreground size-6" aria-hidden="true" />
      </div>

      <p className="access-wall__status text-muted-foreground text-xs font-medium tracking-wider uppercase">
        {status}
      </p>

      <h1
        ref={headingRef}
        tabIndex={-1}
        className="access-wall__title text-foreground text-xl font-semibold tracking-tight outline-none"
      >
        {title}
      </h1>

      <p className="access-wall__description text-muted-foreground text-sm leading-relaxed">
        {description}
      </p>

      <div className="access-wall__actions space-y-2">
        {actions.map((action, index) => {
          const control = {
            "aria-label": action.label,
            title: action.title,
            "data-testid": `access-wall__${action.testId}--${variant}`,
          };
          const emphasis = index === 0 ? "default" : "outline";
          if (action.testId === SIGN_IN_TEST_ID && onSignIn) {
            return (
              <Button
                key={action.testId}
                type="button"
                variant={emphasis}
                className="w-full"
                onClick={onSignIn}
                {...control}
              >
                {action.label}
              </Button>
            );
          }
          return (
            <Link
              key={action.testId}
              href={safeHref(action.href)}
              className={cn(buttonVariants({ variant: emphasis }), "w-full")}
              {...control}
            >
              {action.label}
            </Link>
          );
        })}
      </div>
    </div>
  );
}
