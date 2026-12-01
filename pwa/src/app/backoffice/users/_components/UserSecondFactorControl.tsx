"use client";

import { useId, useState } from "react";
import { MutationError } from "@/components/erpify";
import { Button } from "@/components/ui/button";
import { container } from "@/context/shared/dependency-injection/infrastructure/Container";
import { ResetUserSecondFactor } from "@/context/backoffice/user/application/ResetUserSecondFactor";
import type { User } from "@/context/backoffice/user/domain/User";
import { Permission } from "@/context/shared/access/domain/Permission";
import { Can } from "@/context/shared/access/infrastructure/ui";
import { useSession } from "@/context/shared/access/application/useSession";
import type { PasswordProof } from "@/context/shared/access/domain/PasswordProof";
import { SecondFactorProblemType } from "@/context/shared/access/domain/SecondFactor";
import { HttpError } from "@/context/shared/http-client/domain/HttpError";
import { toastNotifier } from "@/context/shared/notification/infrastructure/Toast";
import type { ProblemDetails } from "@/context/shared/error/domain/ProblemDetails";
import {
  CurrentPasswordDialog,
  isRefusedPasswordProof,
} from "@/app/backoffice/_components/CurrentPasswordDialog";
import { isOwnIdentity } from "../_lib/isOwnIdentity";

interface UserSecondFactorControlProps {
  user: User;
  /** Re-reads the detail, which a reset changes. */
  onChanged: () => void;
}

/**
 * The administrative reset of another identity's second factor, gated by `users.resetSecondFactor` and offered only
 * where the detail says an ENABLED factor exists — for when the owner lost both the authenticator and the recovery
 * codes. The reset removes the factor and its codes, ends every session of the target and mails its owner; the target
 * then signs in with the password alone and may enrol again.
 *
 * The button sends nothing: the {@link CurrentPasswordDialog} that follows collects the CALLER's password (and the
 * caller's own code, when they hold a factor), so a borrowed session cannot strip another person's factor.
 *
 * A **locked** factor is stated, and resetting it needs an explicit confirmation first (owner, 2026-11-30): ten wrong
 * codes were entered behind the right password, so somebody else very likely knows it, and the reset leaves the
 * account to that password until the owner changes it. The confirmation travels as `confirmLockedFactor: true`; if the
 * lock lands after the detail was read, the API answers 409 `second-factor-locked-confirmation-required`, which stays
 * on the persistent banner while the control states the lock it was just told about and asks for the confirmation.
 * Re-reading the detail there instead would unmount this control and the banner with it.
 *
 * On the operator's own identity it offers nothing: one's own factor is turned off from the profile, with a code.
 */
export function UserSecondFactorControl({
  user,
  onChanged,
}: Readonly<UserSecondFactorControlProps>) {
  const { session } = useSession();
  const [problem, setProblem] = useState<ProblemDetails | null>(null);
  const [confirming, setConfirming] = useState(false);
  const [lockAcknowledged, setLockAcknowledged] = useState(false);
  // The API said the factor is locked although the detail did not: a lock that landed after the read.
  const [lockReported, setLockReported] = useState(false);
  const acknowledgeId = useId();

  if (!user.secondFactorEnabled) {
    return null;
  }

  if (isOwnIdentity(session, user.id)) {
    return (
      <Can permission={Permission.USERS_RESET_SECOND_FACTOR}>
        <section className="user-second-factor border-border space-y-1 rounded-md border p-4">
          <h2 className="text-foreground text-base font-semibold">Two-step verification</h2>
          <p className="text-muted-foreground text-sm" data-testid="user-second-factor__self">
            You cannot reset your own second factor here. Turn it off from your profile, with a code
            from your authenticator app or one of your recovery codes.
          </p>
        </section>
      </Can>
    );
  }

  const locked = user.secondFactorLocked || lockReported;

  // A refused proof is the dialog's to show on its field, so it is handed back; every other failure is surfaced here
  // and the dialog closes behind it.
  const reset = async (proof: PasswordProof): Promise<void> => {
    try {
      await container
        .get<ResetUserSecondFactor>("BackOfficeResetUserSecondFactor")
        .run(user.id, { proof, confirmLockedFactor: locked && lockAcknowledged });
      setProblem(null);
      setLockAcknowledged(false);
      toastNotifier.success("Second factor reset", { description: user.email });
      onChanged();
    } catch (err) {
      if (!(err instanceof HttpError)) throw err;
      if (isRefusedPasswordProof(err)) throw err;
      if (err.problem.type === SecondFactorProblemType.LOCKED_CONFIRMATION_REQUIRED) {
        setLockReported(true);
        setLockAcknowledged(false);
      }
      setProblem(err.problem);
      toastNotifier.error("Couldn't reset the second factor — see error details");
    }
  };

  return (
    <Can permission={Permission.USERS_RESET_SECOND_FACTOR}>
      <section
        className="user-second-factor border-border space-y-3 rounded-md border p-4"
        data-testid="user-second-factor"
      >
        <div className="space-y-1">
          <h2 className="text-foreground text-base font-semibold">Two-step verification</h2>
          <p className="text-muted-foreground text-sm">
            This member has two-step verification on. If they lost both their authenticator app and
            their recovery codes, reset it: they will sign in with their password alone and can set
            it up again. Every session they have open is ended, and they are told by email.
          </p>
        </div>

        {locked ? (
          <div
            className="user-second-factor__locked border-warning/40 bg-warning/10 space-y-2 rounded-md border p-3"
            data-testid="user-second-factor__locked"
          >
            <p className="text-foreground text-sm font-medium">
              Their second step is locked after ten wrong codes.
            </p>
            <p className="text-foreground text-sm">
              Whoever entered those codes knew the password, so somebody else very likely knows it.
              Resetting leaves the account protected by that password alone until they change it;
              they are told to change it now.
            </p>
            <div className="flex items-start gap-2">
              <input
                id={acknowledgeId}
                type="checkbox"
                className="mt-0.5 size-4"
                checked={lockAcknowledged}
                onChange={(event) => setLockAcknowledged(event.target.checked)}
                data-testid="user-second-factor__confirm-locked"
              />
              <label htmlFor={acknowledgeId} className="text-foreground text-sm">
                I understand, and I have confirmed with this member that they lost access to their
                authenticator.
              </label>
            </div>
          </div>
        ) : null}

        {problem ? (
          <MutationError
            problem={problem}
            onDismiss={() => setProblem(null)}
            testId="user-second-factor__error"
            action={
              problem.type === SecondFactorProblemType.NOT_ENROLLED ? (
                <Button
                  type="button"
                  variant="outline"
                  size="sm"
                  onClick={onChanged}
                  aria-label="Reload this user"
                  title="Reload this user"
                  data-testid="user-second-factor__reload"
                >
                  Reload user
                </Button>
              ) : undefined
            }
          />
        ) : null}

        <div>
          <Button
            type="button"
            variant="destructive"
            size="sm"
            disabled={locked && !lockAcknowledged}
            onClick={() => setConfirming(true)}
            aria-label="Reset second factor"
            title={`Reset the second factor of ${user.email}`}
            data-testid="user-second-factor__reset"
          >
            Reset second factor
          </Button>
        </div>
      </section>
      <CurrentPasswordDialog
        open={confirming}
        onOpenChange={setConfirming}
        title="Reset this member's second factor"
        description={`Enter your password to reset the second factor of ${user.email}. Their recovery codes stop working and every session they have open is ended.`}
        confirmLabel="Reset second factor"
        tone="destructive"
        helper="Resetting another member's second factor asks for your password, so a borrowed session cannot do it."
        testIdPrefix="user-second-factor-proof"
        onConfirm={reset}
      />
    </Can>
  );
}
