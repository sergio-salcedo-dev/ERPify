"use client";

import type { User } from "@/context/backoffice/user/domain/User";
import { ImageDisplay, MonogramAvatar } from "@/components/erpify";
import { revisionOf, userAvatarUrl } from "../_lib/userAvatarUrl";

/**
 * The initials tile a user shows when there is no avatar to show. Fed the local part of the
 * address because `initials()` reads a single word as a name and takes its first two characters —
 * on a whole address that yields "A@".
 */
export function UserMonogram({ email }: Readonly<{ email: string }>) {
  return <MonogramAvatar name={email.split("@")[0]} className="size-full rounded-none text-xs" />;
}

interface UserAvatarProps {
  user: Pick<User, "id" | "email" | "hasAvatar" | "updatedAt">;
  className?: string;
  testId?: string;
}

/**
 * A user's avatar for the read-only surfaces. The owner route is requested only when the row says
 * one is held, so a list of users that mostly hold none costs no reads; a held avatar that cannot
 * be loaded falls back to the monogram like a missing one. Decorative (`alt=""`): the email is
 * always rendered beside it. The row's `updatedAt` is the URL's revision: a change of avatar moves it, so
 * a replaced avatar and a row whose first load failed are both a URL the `<img>` has not tried.
 */
export function UserAvatar({ user, className, testId }: Readonly<UserAvatarProps>) {
  return (
    <ImageDisplay
      src={user.hasAvatar ? userAvatarUrl(user.id, revisionOf(user.updatedAt)) : null}
      alt=""
      placeholder={<UserMonogram email={user.email} />}
      className={className}
      testId={testId}
    />
  );
}
