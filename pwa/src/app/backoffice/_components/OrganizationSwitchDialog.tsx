"use client";

import { useId, useState, type ComponentProps } from "react";
import { useTranslations } from "next-intl";
import { Button } from "@/components/ui/button";
import {
  Dialog,
  DialogContent,
  DialogDescription,
  DialogFooter,
  DialogHeader,
  DialogTitle,
} from "@/components/ui/dialog";
import {
  SwitchPhase,
  type OrganizationSwitch,
} from "@/context/shared/access/application/useOrganizationSwitch";
import type { Membership } from "@/context/shared/access/domain/Identity";
import { OrganizationList } from "@/context/shared/access/infrastructure/ui";
import { hasUnsavedWork } from "@/context/shared/navigation/application/unsavedWork";

interface OrganizationSwitchDialogProps {
  open: boolean;
  onOpenChange: (open: boolean) => void;
  memberships: readonly Membership[];
  organizationSwitch: OrganizationSwitch;
  /** Where the focus goes when it closes. */
  finalFocus: ComponentProps<typeof DialogContent>["finalFocus"];
}

/**
 * Choosing another organization, being asked about what would be lost, and waiting for the page of the one chosen.
 *
 * It cannot be closed from the moment the server is asked: what it covers is about to belong to the organization that
 * was left, or already does.
 */
export function OrganizationSwitchDialog({
  open,
  onOpenChange,
  memberships,
  organizationSwitch,
  finalFocus,
}: Readonly<OrganizationSwitchDialogProps>) {
  const t = useTranslations("shell.organization");
  const explanationId = useId();
  const [asksAbout, setAsksAbout] = useState<Membership | null>(null);
  const { phase, target, switchTo, load } = organizationSwitch;
  const isHeld = phase !== SwitchPhase.IDLE;

  const close = (): void => {
    setAsksAbout(null);
    onOpenChange(false);
  };

  const start = (membership: Membership): void => {
    close();
    void switchTo(membership);
  };

  const choose = (membership: Membership): void => {
    if (hasUnsavedWork()) setAsksAbout(membership);
    else start(membership);
  };

  const isStalled = phase === SwitchPhase.STALLED;

  const heading = () => {
    if (isStalled && target) {
      return (
        <>
          <DialogTitle className="pr-0 leading-snug break-words">
            {t("stalled.title", { name: target.organizationName })}
          </DialogTitle>
          <DialogDescription id={explanationId}>{t("stalled.body")}</DialogDescription>
        </>
      );
    }
    if (asksAbout) {
      return (
        <>
          <DialogTitle className="leading-snug">{t("unsaved.title")}</DialogTitle>
          <DialogDescription id={explanationId} className="break-words">
            {t("unsaved.body", { name: asksAbout.organizationName })}
          </DialogDescription>
        </>
      );
    }
    return (
      <>
        <DialogTitle>{t("change")}</DialogTitle>
        <DialogDescription>{t("instructions")}</DialogDescription>
      </>
    );
  };

  const answers = () => {
    if (isStalled) {
      return (
        <DialogFooter>
          <Button
            type="button"
            // The list this replaces held the focus.
            // eslint-disable-next-line jsx-a11y/no-autofocus
            autoFocus
            aria-describedby={explanationId}
            onClick={load}
            data-testid="organization-switch__load"
          >
            {t("stalled.load")}
          </Button>
        </DialogFooter>
      );
    }
    if (asksAbout) {
      return (
        <DialogFooter>
          <Button
            type="button"
            variant="outline"
            // The list this replaces held the focus, and the safe answer takes it.
            // eslint-disable-next-line jsx-a11y/no-autofocus
            autoFocus
            aria-describedby={explanationId}
            onClick={close}
            data-testid="organization-switch__stay"
          >
            {t("unsaved.stay")}
          </Button>
          <Button
            type="button"
            variant="destructive"
            onClick={() => start(asksAbout)}
            data-testid="organization-switch__discard"
          >
            {t("unsaved.discard")}
          </Button>
        </DialogFooter>
      );
    }
    return undefined;
  };

  return (
    <Dialog
      open={open || isHeld}
      onOpenChange={(next) => {
        if (next) onOpenChange(true);
        else if (!isHeld) close();
      }}
    >
      <DialogContent
        showCloseButton={!isHeld}
        finalFocus={finalFocus}
        className="organization-switch flex max-h-[85dvh] flex-col sm:max-w-md"
        data-testid="organization-switch"
      >
        <DialogHeader>{heading()}</DialogHeader>
        <OrganizationList
          memberships={memberships}
          marksCurrent
          opening={isStalled ? null : target}
          onChoose={choose}
          instead={answers()}
        />
      </DialogContent>
    </Dialog>
  );
}
