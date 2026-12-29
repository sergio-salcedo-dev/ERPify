"use client";

import { useEffect, useMemo, useRef, useState } from "react";
import { useRouter, usePathname } from "next/navigation";
import { useTranslations } from "next-intl";
import { Menu, Bell, PanelLeftClose, PanelLeftOpen, Search } from "lucide-react";
import {
  ImageDisplay,
  LanguageSwitcher,
  Logo,
  MonogramAvatar,
  NoticeBanner,
  SidebarItem,
  ThemeToggle,
} from "@/components/erpify";
import { Button } from "@/components/ui/button";
import {
  DropdownMenu,
  DropdownMenuContent,
  DropdownMenuGroup,
  DropdownMenuItem,
  DropdownMenuLabel,
  DropdownMenuSeparator,
  DropdownMenuTrigger,
} from "@/components/ui/dropdown-menu";
import { Sheet, SheetContent, SheetHeader, SheetTitle, SheetTrigger } from "@/components/ui/sheet";
import { TooltipProvider } from "@/components/ui/tooltip";
import { sectionTitleFor } from "./_lib/sectionTitle";
import {
  useBackofficeMenu,
  type NavItem,
  type NavSubItem,
  type NavAction,
} from "./_lib/backofficeMenu";
import { permittedAccountEntries, permittedMenuGroups } from "./_lib/menuAccess";
import { activeEntryPath, activeItem, isItemPlanned } from "./_lib/menuState";
import { PlannedModules, isPlannedPath } from "./_lib/plannedModules";
import { goToDestinations } from "./_lib/goToDestinations";
import { userAvatarUrl } from "./_lib/userAvatarUrl";
import { GoToPalette } from "./_components/GoToPalette";
import { MobileNavEntry } from "./_components/MobileNavEntry";
import { MovedSessionNotice } from "./_components/MovedSessionNotice";
import { OrganizationChoiceGate } from "./_components/OrganizationChoiceGate";
import { OrganizationControl } from "./_components/OrganizationControl";
import { OrganizationSwitchDialog } from "./_components/OrganizationSwitchDialog";
import { RecoveryEnrolmentGate } from "./_components/RecoveryEnrolmentGate";
import {
  RequireAuth,
  DevSessionSwitcher,
  OrganizationSwitchError,
  RecoveryReadinessProvider,
} from "@/context/shared/access/infrastructure/ui";
import { useOrganizationSwitch } from "@/context/shared/access/application/useOrganizationSwitch";
import { useSession } from "@/context/shared/access/application/useSession";
import { useCanRole } from "@/context/shared/access/application/useCan";
import { useRecoveryReadiness } from "@/context/shared/access/application/useRecoveryReadiness";
import { activeMembership } from "@/context/shared/access/domain/memberships";
import { Role } from "@/context/shared/access/domain/Role";
import { isDevToolsAvailable } from "@/context/shared/dev-tools/domain/isDevToolsAvailable";
import { Routes } from "@/context/shared/routing/domain/Routes";
import { beginSignOutDeparture } from "@/context/shared/navigation/infrastructure/signOutDeparture";
import type { HardNavigationFailure } from "@/context/shared/navigation/infrastructure/hardNavigate";
import {
  currentDeparture,
  DepartureReason,
} from "@/context/shared/navigation/application/departure";
import { toastNotifier } from "@/context/shared/notification/infrastructure/Toast";

const SIDEBAR_STORAGE_KEY = "erpify:sidebar-open";

// How long sign-out waits for the server revoke before leaving anyway, handed to the
// transport rather than enforced here: a request that never settles leaves the user on a page
// that looks signed in and answers nothing, and "no request hangs forever" is an invariant of
// the transport, not of a layout. What stays this component's to decide is the NUMBER — how
// long *this* interaction is willing to wait — which is why it is passed in rather than
// inherited from the client's default.
const SIGN_OUT_BUDGET_MS = 3_000;

function afterMs(ms: number): { elapsed: Promise<void>; cancel: () => void } {
  let timer: ReturnType<typeof setTimeout>;
  const elapsed = new Promise<void>((resolve) => {
    timer = setTimeout(resolve, ms);
  });
  return { elapsed, cancel: () => clearTimeout(timer) };
}

/**
 * Where the sign-out interaction is. `leaving` is the in-flight window; the other three are the
 * ways it can end with the user still here. They stay distinct because their BEHAVIOUR differs —
 * `superseded` must not release a departure it never won, and must not raise a toast under the
 * expiry curtain — not because they are different things to SAY. What the user is told is one
 * message; see {@link useSignOutMessages}.
 */
const SignOut = {
  IDLE: "idle",
  LEAVING: "leaving",
  REFUSED: "refused",
  STALLED: "stalled",
  SUPERSEDED: "superseded",
} as const;
type SignOut = (typeof SignOut)[keyof typeof SignOut];

/**
 * The one thing that is true in all three ways this window can end with the user still here, and
 * the only one of them they can perceive.
 *
 * Three states used to carry three sentences — a refusal, a navigation taking too long, and a
 * navigation another caller superseded. That is the difference seen from the code. From the chair
 * it is one event: they pressed Sign out and they are still here. Naming the mechanism
 * ("another redirect took over") explains our internals to someone who never asked, and the
 * distinction it draws is one no user can act on differently.
 *
 * What it deliberately does NOT claim, and this is the constraint the wording is built around:
 * that they are still signed IN. `logout()` revokes the server session before any of this and
 * swallows its own failures by contract, so the session may well be gone while the document
 * stayed — "we couldn't sign you out" would be a guess stated as a fact. "Didn't finish" is true
 * either way, and "try again" is safe either way, because a repeat sign-out on an
 * already-revoked session is a no-op that still leaves.
 *
 * Emptying a live region announces NOTHING — a `role="status"` speaks on insertion — so every
 * state that ends the window carries a message. Falling back to "" is what made the recovery path
 * silent once: the user heard "Signing out…", then nothing, while the affordance quietly reverted.
 */
function useSignOutMessages(): Record<SignOut, string> {
  const t = useTranslations("shell");
  const unfinished = t("signOut.unfinished");
  return {
    [SignOut.IDLE]: "",
    [SignOut.LEAVING]: t("signOut.leaving"),
    [SignOut.REFUSED]: unfinished,
    [SignOut.STALLED]: unfinished,
    [SignOut.SUPERSEDED]: unfinished,
  };
}

/**
 * How each way a navigation leaves the user here reads on this affordance. Keyed by every report
 * there is, so a new one cannot be added without deciding it here. `preempted` — another navigation
 * took the document from this one — reads like a navigation that did not finish: from the chair
 * the sign-out is still not done.
 */
const SIGN_OUT_OUTCOME: Record<HardNavigationFailure, SignOut> = {
  refused: SignOut.REFUSED,
  superseded: SignOut.SUPERSEDED,
  preempted: SignOut.STALLED,
  "not-committed": SignOut.STALLED,
};

/**
 * The standing warning an administrator without a live recovery secret sees on every back-office
 * page. Without one, the email-keyed lockout an attacker can hold has no way back for the one
 * account that can undo it.
 *
 * Shown only on a KNOWN `not-live` verdict and only for `ADMIN` as the session's server-issued
 * roles state it: a read in flight or one that failed says nothing, because "we could not tell"
 * is no grounds to tell anyone they hold nothing. It is not dismissible — minting a secret is
 * what removes it — and it is a named landmark, never a live region, so standing on every page
 * never re-announces it on every navigation.
 */
function RecoveryReadinessNotice() {
  const t = useTranslations("shell");
  const isAdmin = useCanRole(Role.ADMIN);
  const { readiness } = useRecoveryReadiness();
  if (!isAdmin || readiness.kind !== "not-live") return null;
  // The wording per reason, and where it sends the reader to resolve it.
  const copy = {
    none: { text: t("recovery.none.text"), link: t("recovery.none.link") },
    expired: { text: t("recovery.expired.text"), link: t("recovery.expired.link") },
  }[readiness.reason];

  return (
    <NoticeBanner
      label={t("recovery.label")}
      tone="warning"
      text={copy.text}
      link={{ href: Routes.PROFILE, label: copy.link }}
      testId={`bo-layout__recovery-notice--${readiness.reason}`}
      linkTestId="bo-layout__recovery-notice-link"
    />
  );
}

export default function BackOfficeLayoutClient({
  children,
}: Readonly<{ children: React.ReactNode }>) {
  const t = useTranslations("shell");
  const routes = useTranslations("routes");
  const signOutMessages = useSignOutMessages();
  const menu = useBackofficeMenu();
  const [isSidebarOpen, setIsSidebarOpen] = useState(false);
  const [isGoToOpen, setIsGoToOpen] = useState(false);
  const [isCompact, setIsCompact] = useState(() => {
    if (globalThis.window === undefined) return false;
    const stored = globalThis.localStorage.getItem(SIDEBAR_STORAGE_KEY);
    return stored === null ? false : stored !== "1";
  });
  const router = useRouter();
  const pathname = usePathname();
  const sectionTitle = sectionTitleFor(pathname, menu.sectionTitles);
  const { logout, session } = useSession();
  const organizationSwitch = useOrganizationSwitch(Routes.BACKOFFICE);
  const [isOrganizationsOpen, setIsOrganizationsOpen] = useState(false);
  const organization = session ? activeMembership(session.user) : undefined;

  useEffect(() => {
    if (globalThis.window === undefined) return;
    globalThis.localStorage.setItem(SIDEBAR_STORAGE_KEY, isCompact ? "0" : "1");
  }, [isCompact]);

  useEffect(() => {
    function handleKey(event: KeyboardEvent): void {
      if (!(event.metaKey || event.ctrlKey)) return;
      const key = event.key.toLowerCase();
      if (key === "b") {
        event.preventDefault();
        setIsCompact((compact) => !compact);
      } else if (key === "k") {
        // Claimed from the browser, which would otherwise move the focus to its own search box.
        event.preventDefault();
        // Never on top of another dialog — a delete confirmation, the mobile drawer, the palette
        // itself: stacking a second modal over one waiting for an answer strands its focus trap.
        // Closed dialogs unmount, so a dialog in the document is an open one.
        if (globalThis.document.querySelector('[role="dialog"], [role="alertdialog"]') === null) {
          setIsGoToOpen(true);
        }
      }
    }
    globalThis.addEventListener("keydown", handleKey);
    return () => globalThis.removeEventListener("keydown", handleKey);
  }, []);

  // Focus follows the route. Next calls `.focus()` on the first host node of the changed segment
  // (`layout-router.js`), and that node is the page's own root, which carries no `tabIndex` — so
  // the call is a no-op and focus stays on `<body>`: after a client navigation the next Tab
  // restarts at the skip link and walks the whole chrome before reaching content. `<main>` takes
  // the focus here instead of every page root taking a `tabIndex` of its own, which is also what
  // makes the skip link land (a fragment link moves focus only to a focusable target).
  //
  // Keyed on `usePathname()`, never on the full URL: the lists write their filters and cursor to
  // the query string, so keying on that would pull focus out of a filter input on every keystroke.
  //
  // A page that claimed the focus itself keeps it. The create routes' first field carries
  // `autoFocus`, which React applies in the commit phase — before this passive effect — so the
  // guard reads it as already placed and yields. Only a stranded `<body>` is corrected.
  //
  // A menu click therefore keeps the focus on the button that did it, which survives the
  // navigation: the next Tab continues from there, and a parent entry that just expanded its
  // sub-items keeps them next in the order. What strands `<body>` is a trigger that goes away —
  // an in-page link, the mobile drawer closing over itself, a redirect — and that is the case
  // this corrects. Moving focus on every navigation is the stronger reading of "focus follows
  // content"; it would cost that submenu behaviour, so it is a decision rather than an omission.
  const mainRef = useRef<HTMLElement | null>(null);
  const hasNavigatedRef = useRef(false);

  useEffect(() => {
    if (!hasNavigatedRef.current) {
      hasNavigatedRef.current = true;
      return;
    }
    const active = globalThis.document.activeElement;
    if (active !== null && active !== globalThis.document.body) return;
    mainRef.current?.focus({ preventScroll: true });
  }, [pathname]);

  // The mobile Sheet never strands <body>, so the effect above never fires for it: the item a
  // click lands on stays focused until the Sheet's own close (Base UI's modal-dialog default)
  // returns focus to the hamburger trigger, which — measured live — lands well after the route
  // has already changed. `handleNavigation` is the only path that closes the Sheet to go
  // somewhere, so it is the one place that can tell a navigating close from Escape/backdrop/the
  // X button, which must still return focus to the trigger (the correct default for a dialog
  // that closes without going anywhere). Read via the Sheet's own `finalFocus`, timed to when it
  // actually unmounts, rather than trying to race the route-focus effect above against an
  // animation neither controls.
  //
  // Armed only once navigation is certain, not on entry to `handleNavigation`: that function is
  // also the desktop sidebar's and the top-bar dropdown's handler, neither of which opens the
  // mobile Sheet, and armed-but-never-consumed would sit `true` until the Sheet next closes for
  // an unrelated reason (Escape, with no navigation) and misdirect that close's focus. `isLeaving`
  // gates two branches to a no-op return with the Sheet already closing — a click landing there
  // still closes the mobile Sheet without navigating anywhere, and must not claim otherwise.
  const closingSheetViaNavigationRef = useRef(false);

  // Filtered once, here, because the desktop sidebar and the mobile drawer render the same model
  // through different JSX: filtering at either render site would leave the other painting an entry
  // the role cannot open. Hiding is an affordance decision only — every route keeps its own gate,
  // since the URL can be typed.
  const menuGroups = useMemo(
    () => permittedMenuGroups(session, menu.groups),
    [session, menu.groups],
  );

  // Sign-out is in flight. State rather than a ref because the click closes the menu, so a
  // second attempt needs it reopened — an asynchronous gap a re-render always wins.
  const [signOut, setSignOut] = useState<SignOut>(SignOut.IDLE);
  const isLeaving = signOut === SignOut.LEAVING;
  // A failure is an action error, so it is `assertive` per DESIGN.md and — unlike the busy
  // window, whose sighted affordance is the relabelled entry — it is VISIBLE. Every surface
  // but the expanded sidebar closes over that entry on activation, and on the sidebar a
  // silent revert cannot distinguish "failed" from "never started", so an sr-only-only
  // failure is the silent dismissal pwa/CLAUDE.md forbids.
  // `SUPERSEDED` belongs here now, and its absence was a real gap rather than a nuance: it
  // rendered `sr-only` and `polite`, so the only person who learned the sign-out had not happened
  // was one using a screen reader. That was defensible while the report meant "someone else is
  // leaving with the document" — it is not, now that it arrives only once nobody left.
  const isSignOutFailure =
    signOut === SignOut.REFUSED || signOut === SignOut.STALLED || signOut === SignOut.SUPERSEDED;

  const handleNavigation = (path: string, action?: NavAction) => {
    // Read before closing: this is the only signal, once the Sheet is shut, of whether it WAS
    // the mobile Sheet that just closed (desktop's sidebar and the top-bar dropdown call this
    // same function and never open it).
    const closingMobileSheet = isSidebarOpen;
    setIsSidebarOpen(false);
    if (action === "sign-out") {
      // A second click POSTs a second revoke against a session the first one already
      // revoked, and schedules a second navigation behind it. Reachable for as long as the
      // first revoke is outstanding: the click closes the menu, so it needs the menu
      // reopened, which is exactly the window SIGN_OUT_BUDGET_MS bounds.
      if (isLeaving) return;
      if (closingMobileSheet) closingSheetViaNavigationRef.current = true;
      setSignOut(SignOut.LEAVING);
      // Started HERE, before anything else in this branch: the revoke below drops the session
      // cookie, so everything already in flight — a dashboard poll, a Mercure authorize, a list
      // refetch — 401s inside this window, and the transport bounces a 401 to
      // `/login?reason=session-expired` unless a departure is already claimed. That second
      // navigation generally wins, so a user who asked to sign out used to land on "session
      // expired". The transport's exemption for the revoke CALL never covered its neighbours.
      //
      // One claim, three readers: this single flight, `RequireAuth` (which must not race its own
      // redirect against a navigation already leaving) and `SessionExpiryCurtain` (which reads
      // the REASON, so a sign-out does not raise a screen saying the session expired). Who holds
      // it, when it passes to this sign-out and who releases it are `beginSignOutDeparture`'s.
      const departure = beginSignOutDeparture();
      // `action` is what makes this sign out. The destination below is hard-coded to HOME and
      // this entry's own `path` is never read on this branch. Two tests hold the two together,
      // one per direction: the model guard asserts the entry's declared path, and the
      // per-surface sign-out cases assert where this branch actually lands.
      //
      // logout() revokes the server session (dropping its cookie) then clears client state, and
      // gives the revoke SIGN_OUT_BUDGET_MS to answer so the cookie is normally gone before
      // leaving. Then leave the authenticated area with a full-document navigation rather than
      // router.push: an SPA push keeps this guarded subtree mounted, so RequireAuth observes the
      // just-cleared session mid-transition and redirects to /login before the push to HOME
      // commits. A hard navigation discards all in-memory client state and lands on the public
      // landing unconditionally — and it fires even if the server revoke failed.
      // The budget is raced here AND handed to the transport, and the two are not
      // alternatives. The transport bound covers a REQUEST; this one covers the OPERATION,
      // and only the second keeps the interaction from being pinned on something that is not
      // a fetch. It is also what makes the recovery below reachable at all: logout() clears
      // the session in its own `finally`, and the guarded subtree this menu lives in — the
      // status region included — goes away with it. Waiting for logout() to settle before
      // navigating therefore guarantees there is nothing left to announce into. When the
      // budget wins instead, the session is still live, the subtree is still mounted, and a
      // navigation that does not commit is exactly the case the recovery states.
      const budget = afterMs(SIGN_OUT_BUDGET_MS);
      void Promise.race([logout(SIGN_OUT_BUDGET_MS), budget.elapsed])
        .catch(() => {
          // logout() swallows its own failures by contract; this is the belt for one that stops
          // doing so, because a rejection here would otherwise surface as an unhandled rejection
          // *after* the navigation below has already been scheduled.
        })
        .finally(() => {
          budget.cancel();
          // Both ways the document can stay are handled, not just the one that raises: a
          // sandboxed navigable IGNORES a navigation silently, and keying recovery on the throw
          // left `isLeaving` latched for the life of the document — every menu-driven navigation
          // dropped from then on, with an sr-only string as the only feedback.
          departure.leave(Routes.HOME, (failure) => {
            const outcome = SIGN_OUT_OUTCOME[failure];
            if (outcome === SignOut.SUPERSEDED) {
              // Another hard navigation already owned the document, and it has now demonstrably
              // stayed — sign-out itself did not fail, it just wasn't the one leaving, and the
              // one that was is not leaving either. Reaching here at all means the window is
              // over, which is why releasing the affordance below is no longer early: while the
              // winner was still pending this callback had not been called yet. Not a failure of
              // this interaction, so no REFUSED/STALLED styling — but still a real, non-empty
              // live-region message: an adversarial pass caught the earlier silent-IDLE version
              // of this branch reproducing the exact defect the comment above already closed for
              // REFUSED/STALLED.
              setSignOut(SignOut.SUPERSEDED);
              // The toast is what REFUSED/STALLED lean on for the case their own subtree is
              // already unmounted. It is skipped while the departure still reads SESSION_EXPIRED:
              // that is an expiry bounce which kept its claim, <SessionExpiryCurtain> is mounted
              // over this entire subtree, its role="alert" already announced the state, and
              // Sonner's viewport sits BELOW the curtain's z-index, so a toast raised now would
              // enqueue and never paint. Any other winner announced nothing of its own.
              // `error`, like the other two: one message at two severities is the same incoherence
              // one event at three messages was.
              if (currentDeparture() !== DepartureReason.SESSION_EXPIRED) {
                toastNotifier.error(signOutMessages[SignOut.SUPERSEDED]);
              }
              return;
            }
            setSignOut(outcome);
            // The status region is no longer guaranteed to still be mounted by the time an
            // outcome is known (RequireAuth may already have unmounted it), so the outcome
            // itself is announced here instead — reaching the user regardless of what the
            // guarded subtree is doing.
            toastNotifier.error(signOutMessages[outcome]);
            // The departure this sign-out owns is released once this returns, which re-enables
            // RequireAuth's own redirect: the navigation did not commit, so the ordinary
            // unauthenticated-route guard takes back over.
          });
        });
      return;
    }
    // Gated too: a sidebar click during the sign-out window would route somewhere the
    // pending navigation is about to tear down, losing whatever the user typed there. Only
    // menu-driven navigation reaches here — the logo and any link inside the page are next/link
    // and route on their own.
    if (isLeaving) return;
    if (closingMobileSheet) closingSheetViaNavigationRef.current = true;
    // A failure message describes one interaction, not the rest of the document's life: left
    // standing it stays in the accessibility tree through every later route change.
    setSignOut(SignOut.IDLE);
    router.push(path);
  };

  // The top-bar menu mirrors the sidebar's Account group rather than declaring its own
  // entries, so the two can never drift. Logout is split out: it is the only entry whose
  // target leaves the back office, and it reads as destructive.
  // Filtered ONCE into an item, never per render site: the account entries are painted by three
  // surfaces (top-bar dropdown, sidebar footer, mobile drawer) through three different JSX blocks,
  // so a list filtered for one of them leaves the other two offering doors the role cannot open.
  const accountEntries = permittedAccountEntries(session, menu.account.subItems ?? []);
  const permittedAccountItem: NavItem = { ...menu.account, subItems: accountEntries };
  const accountLinks = accountEntries.filter((entry) => entry.action !== "sign-out");
  const accountLogout = accountEntries.find((entry) => entry.action === "sign-out");

  // One derivation, so the entry cannot read as busy on one surface and idle on another. It is
  // only *visible* on the expanded sidebar, though: clicking closes the dropdown and the mobile
  // drawer, so on those paths the entry is unmounted before it could show anything. That is what
  // the status region below is for — it survives the menu closing, and no attribute on an element
  // that no longer exists can announce anything.
  const isEntryLeaving = (entry: NavSubItem) => isLeaving && entry.action === "sign-out";
  const entryLabel = (entry: NavSubItem) =>
    isEntryLeaving(entry) ? t("signOut.leaving") : entry.name;
  // Applied to EVERY parent, not only the account one. `action` lives on NavSubItem, which
  // every group shares, and SidebarItem forwards it — so a group sub-item that ever carries
  // the intent would sign the user out while keeping its idle label and staying operable.
  // Handing the derivation to one parent and the raw model to the rest is the same
  // half-support this diff removes from the mobile drawer.
  const activeLeafOf = (item: NavItem): string | undefined =>
    activeEntryPath(
      pathname,
      (item.subItems ?? []).map((entry) => entry.path),
    );
  const currentItem = activeItem(pathname, [
    ...menuGroups.flatMap((group) => group.items),
    permittedAccountItem,
  ]);
  const withEntryState = (item: NavItem) => {
    const activeLeaf = activeLeafOf(item);
    return {
      ...item,
      isPlanned: isItemPlanned(item),
      subItems: item.subItems?.map((entry) => ({
        ...entry,
        name: entryLabel(entry),
        isBusy: isEntryLeaving(entry),
        isActive: entry.path === activeLeaf,
        isPlanned: isPlannedPath(entry.path),
      })),
    };
  };
  const accountEmail = session?.user.email ?? "";
  const accountAvatarUrl =
    session?.user.hasAvatar === true
      ? userAvatarUrl(session.user.id, session.user.avatarRevision)
      : null;
  const destinations = goToDestinations(menuGroups, accountEntries, t("account"));

  return (
    <RequireAuth>
      <OrganizationChoiceGate>
        {/* The only signal that survives the click. Both menus close on activation, so on every
          path but the expanded sidebar the relabelled entry is unmounted before it can say
          anything — and meanwhile the in-flight guard drops every menu-driven navigation for up
          to SIGN_OUT_BUDGET_MS. This announces that window to assistive technology, which is the
          surface that otherwise gets nothing at all. It is `sr-only`, so it states the window
          without showing it: the sighted affordance is the relabelled entry, which survives on
          the expanded sidebar and not on the two menus that close over it. It only has to reach
          the pre-outcome WAIT state — the outcome itself is a toast, which does not depend on
          this guarded subtree still being mounted once it is known.
          `<output>` carries the `status` role natively, so spelling it out would be redundant;
          `aria-live` is spelled out anyway, for the assistive technology that reads the attribute
          and not the implicit mapping. */}
        <output
          aria-live={isSignOutFailure ? "assertive" : "polite"}
          data-testid="bo-layout__leaving-status"
          className={
            isSignOutFailure
              ? "bo-layout__leaving-status border-destructive/30 bg-destructive/10 text-destructive fixed top-4 left-1/2 z-60 -translate-x-1/2 rounded-md border px-3 py-2 text-sm font-medium shadow-sm"
              : "bo-layout__leaving-status sr-only"
          }
        >
          {signOutMessages[signOut]}
        </output>
        <RecoveryReadinessProvider>
          <TooltipProvider>
            <div className="bo-layout min-h-screen bg-background flex font-sans">
              <a
                href="#main-content"
                className="bo-layout__skip-link bg-primary text-primary-foreground sr-only z-50 px-3 py-2 focus:not-sr-only focus:absolute focus:top-2 focus:left-2 focus:rounded-md"
              >
                {t("skipToContent")}
              </a>

              {/* Sidebar Desktop */}
              <aside
                data-testid="bo-layout__sidebar"
                data-sidebar-open={!isCompact}
                className={`bo-layout__sidebar hidden md:flex flex-col bg-card border-r border-border sticky top-0 h-screen shadow-sm transition-all duration-300 ${
                  isCompact ? "w-20" : "w-64"
                }`}
              >
                <div className="bo-layout__sidebar-header flex shrink-0 items-center border-b border-border h-16 px-4">
                  {!isCompact && (
                    <Logo
                      href="/backoffice"
                      variant="badge"
                      size="md"
                      className="bo-layout__logo"
                      iconClassName="bo-layout__logo-icon"
                      textClassName="bo-layout__logo-text"
                    />
                  )}
                  {isCompact && (
                    <Logo
                      href="/backoffice"
                      variant="badge"
                      size="md"
                      iconOnly
                      className="bo-layout__logo bo-layout__logo--compact mx-auto"
                      iconClassName="bo-layout__logo-icon"
                    />
                  )}
                </div>

                <nav className="bo-layout__sidebar-nav relative flex-grow p-3 space-y-6 overflow-y-auto">
                  {menuGroups.map((group) => (
                    <div key={group.id} className="bo-layout__nav-group space-y-1">
                      {!isCompact && (
                        <p className="bo-layout__nav-label text-[10px] font-semibold text-muted-foreground uppercase tracking-widest px-3 mb-2">
                          {group.label}
                        </p>
                      )}
                      {group.items.map((item) => (
                        <SidebarItem
                          key={item.path}
                          {...withEntryState(item)}
                          isActive={item === currentItem}
                          onClick={handleNavigation}
                          isCompact={isCompact}
                        />
                      ))}
                    </div>
                  ))}
                </nav>

                {/* User Profile at bottom */}
                <div className="bo-layout__footer p-3 border-t border-border">
                  {!isCompact && (
                    <p className="bo-layout__nav-label text-[10px] font-semibold text-muted-foreground uppercase tracking-widest px-3 mb-2">
                      {t("account")}
                    </p>
                  )}
                  <SidebarItem
                    {...withEntryState(permittedAccountItem)}
                    isActive={permittedAccountItem === currentItem}
                    onClick={handleNavigation}
                    isCompact={isCompact}
                  />
                </div>
              </aside>

              {/* Mobile Header */}
              <div className="bo-layout__header-mobile md:hidden fixed top-0 left-0 right-0 bg-card border-b border-border h-14 flex items-center justify-between px-4 z-50">
                <Logo
                  href="/backoffice"
                  variant="badge"
                  size="md"
                  iconOnly
                  className="bo-layout__logo-mobile shrink-0"
                  iconClassName="bo-layout__logo-icon"
                />
                <OrganizationControl
                  testId="organization-control__header-mobile"
                  className="mx-2 flex-1"
                  onOpen={() => setIsOrganizationsOpen(true)}
                />
                <div className="bo-layout__header-mobile-actions ml-auto flex shrink-0 items-center gap-1">
                  <Button
                    type="button"
                    variant="ghost"
                    size="icon"
                    aria-label={t("goTo.open")}
                    title={t("goTo.open")}
                    aria-haspopup="dialog"
                    data-testid="bo-layout__header-mobile-search"
                    className="bo-layout__header-mobile-search"
                    onClick={() => setIsGoToOpen(true)}
                  >
                    <Search className="size-5" aria-hidden />
                    <span className="sr-only">{t("goTo.open")}</span>
                  </Button>
                  <ThemeToggle testId="bo-layout__header-mobile-theme" />
                  <Sheet open={isSidebarOpen} onOpenChange={setIsSidebarOpen}>
                    <SheetTrigger
                      render={
                        <button
                          type="button"
                          aria-label={t("navigation.open")}
                          className="bo-layout__toggle-mobile p-2 text-foreground"
                        >
                          <Menu className="w-6 h-6" aria-hidden />
                        </button>
                      }
                    />
                    <SheetContent
                      side="left"
                      className="bo-layout__sidebar-mobile p-0 w-72"
                      finalFocus={() => {
                        const viaNavigation = closingSheetViaNavigationRef.current;
                        closingSheetViaNavigationRef.current = false;
                        // `true` keeps Base UI's own default (return focus to the trigger) for
                        // Escape / backdrop / the X button — a real close, not a navigation. It is
                        // also the fallback if `<main>` were somehow not yet mounted, rather than
                        // handing Base UI a `null` whose meaning this prop never documents.
                        return viaNavigation ? (mainRef.current ?? true) : true;
                      }}
                    >
                      <SheetHeader className="bo-layout__sidebar-mobile-header p-4 flex flex-row items-center justify-between border-b border-border">
                        <SheetTitle className="sr-only">{t("navigation.title")}</SheetTitle>
                        <Logo
                          href="/backoffice"
                          variant="badge"
                          size="md"
                          className="bo-layout__logo-mobile"
                          iconClassName="bo-layout__logo-icon"
                          textClassName="bo-layout__logo-text"
                        />
                      </SheetHeader>
                      {organization ? (
                        <p
                          className="bo-layout__sidebar-mobile-organization border-border border-b px-4 py-3 text-sm font-medium break-words"
                          data-testid="bo-layout__sidebar-mobile-organization"
                        >
                          <span className="sr-only">{t("organization.label")}</span>{" "}
                          {organization.organizationName}
                        </p>
                      ) : null}
                      <nav className="bo-layout__sidebar-mobile-nav p-4 min-h-0 flex-1 space-y-6 overflow-y-auto">
                        {menuGroups.map((group) => (
                          <div key={group.id} className="bo-layout__mobile-group space-y-1">
                            <p className="text-[10px] font-semibold text-muted-foreground uppercase tracking-widest px-4 mb-2">
                              {group.label}
                            </p>
                            {group.items.map((item) => (
                              <MobileNavEntry
                                key={item.path}
                                {...withEntryState(item)}
                                isActive={item === currentItem}
                                onNavigate={handleNavigation}
                              />
                            ))}
                          </div>
                        ))}

                        <div className="bo-layout__mobile-group space-y-1 pt-4 border-t border-border">
                          <p className="text-[10px] font-semibold text-muted-foreground uppercase tracking-widest px-4 mb-2">
                            {t("account")}
                          </p>
                          <MobileNavEntry
                            {...withEntryState(permittedAccountItem)}
                            isActive={permittedAccountItem === currentItem}
                            onNavigate={handleNavigation}
                          />
                        </div>
                        <LanguageSwitcher
                          testId="bo-layout__sidebar-mobile-language"
                          className="bo-layout__sidebar-mobile-language px-4"
                        />
                      </nav>
                    </SheetContent>
                  </Sheet>
                </div>
              </div>

              {/* Main column: desktop top bar + scrollable content */}
              <div className="bo-layout__column flex min-w-0 flex-1 flex-col">
                <header className="bo-layout__topbar hidden md:flex items-center gap-3 bg-card border-b border-border h-16 px-4">
                  <Button
                    type="button"
                    variant="ghost"
                    size="icon-sm"
                    aria-label={isCompact ? t("sidebar.expand") : t("sidebar.collapse")}
                    aria-expanded={!isCompact}
                    title={isCompact ? t("sidebar.expandHint") : t("sidebar.collapseHint")}
                    data-testid="bo-layout__topbar-toggle"
                    onClick={() => setIsCompact((compact) => !compact)}
                    className="bo-layout__topbar-toggle"
                  >
                    {isCompact ? (
                      <PanelLeftOpen className="size-4" aria-hidden />
                    ) : (
                      <PanelLeftClose className="size-4" aria-hidden />
                    )}
                    <span className="sr-only">
                      {isCompact ? t("sidebar.expand") : t("sidebar.collapse")}
                    </span>
                  </Button>

                  <span
                    data-testid="bo-layout__topbar-title"
                    title={sectionTitle}
                    className="bo-layout__topbar-title text-foreground text-sm font-semibold truncate"
                  >
                    {sectionTitle}
                  </span>

                  <div className="bo-layout__topbar-actions ml-auto flex min-w-0 items-center gap-1">
                    <OrganizationControl
                      testId="organization-control__topbar"
                      className="mr-1 max-w-64 lg:max-w-96"
                      onOpen={() => setIsOrganizationsOpen(true)}
                    />
                    {isDevToolsAvailable() ? <DevSessionSwitcher /> : null}
                    <LanguageSwitcher testId="bo-layout__topbar-language" />
                    <ThemeToggle testId="bo-layout__topbar-theme" />
                    <Button
                      type="button"
                      variant="ghost"
                      size="icon-sm"
                      aria-label={t("goTo.open")}
                      title={t("goTo.openHint")}
                      aria-haspopup="dialog"
                      data-testid="bo-layout__topbar-search"
                      className="bo-layout__topbar-search"
                      onClick={() => setIsGoToOpen(true)}
                    >
                      <Search className="size-4" aria-hidden />
                      <span className="sr-only">{t("goTo.open")}</span>
                    </Button>
                    <Button
                      type="button"
                      variant="ghost"
                      size="icon-sm"
                      aria-label={routes("notifications")}
                      title={routes("notifications")}
                      data-testid="bo-layout__topbar-notifications"
                      className="bo-layout__topbar-notifications"
                      onClick={() => handleNavigation(PlannedModules.NOTIFICATIONS.path)}
                    >
                      <Bell className="size-4" aria-hidden />
                      <span className="sr-only">{routes("notifications")}</span>
                    </Button>
                    <DropdownMenu>
                      <DropdownMenuTrigger
                        render={
                          <Button
                            type="button"
                            variant="ghost"
                            size="icon-sm"
                            aria-label={t("accountMenu")}
                            title={t("accountMenu")}
                            data-testid="bo-layout__topbar-account"
                            className="bo-layout__topbar-account"
                          >
                            {/* The avatar is decorative (`alt=""`) and the monogram under it is
                          aria-hidden by contract, so the trigger keeps its own static name in
                          aria-label and the sr-only fallback. The owner route is requested only
                          when the session says an avatar is held. The monogram is fed the local
                          part because `initials()` reads a single-word input as a name and takes
                          its first two characters — on a whole address that yields "A@". */}
                            <ImageDisplay
                              src={accountAvatarUrl}
                              alt=""
                              placeholder={
                                <MonogramAvatar
                                  name={accountEmail.split("@")[0]}
                                  className="size-full rounded-none text-[10px]"
                                />
                              }
                              className="size-6 rounded-md"
                              testId="bo-layout__topbar-avatar"
                            />
                            <span className="sr-only">{t("accountMenu")}</span>
                          </Button>
                        }
                      />
                      <DropdownMenuContent
                        align="end"
                        className="w-56"
                        data-testid="bo-layout__account-menu"
                      >
                        <DropdownMenuGroup>
                          <DropdownMenuLabel className="truncate" title={accountEmail}>
                            {accountEmail}
                          </DropdownMenuLabel>
                          {accountLinks.map((entry) => (
                            <DropdownMenuItem
                              key={entry.testId ?? entry.path}
                              onClick={() => handleNavigation(entry.path, entry.action)}
                              title={entry.name}
                              data-testid={entry.testId ? `${entry.testId}--menu` : undefined}
                            >
                              {entry.icon ? <entry.icon className="size-4" aria-hidden /> : null}
                              {entry.name}
                            </DropdownMenuItem>
                          ))}
                        </DropdownMenuGroup>
                        {accountLogout ? (
                          <>
                            <DropdownMenuSeparator />
                            <DropdownMenuItem
                              variant="destructive"
                              onClick={() =>
                                handleNavigation(accountLogout.path, accountLogout.action)
                              }
                              title={entryLabel(accountLogout)}
                              aria-disabled={isEntryLeaving(accountLogout) || undefined}
                              data-testid={
                                accountLogout.testId ? `${accountLogout.testId}--menu` : undefined
                              }
                            >
                              {accountLogout.icon ? (
                                <accountLogout.icon className="size-4" aria-hidden />
                              ) : null}
                              {entryLabel(accountLogout)}
                            </DropdownMenuItem>
                          </>
                        ) : null}
                      </DropdownMenuContent>
                    </DropdownMenu>
                  </div>
                </header>

                {/* No overflow on <main>: the window is the scroll container (the
              column grows with content), and an overflow value here would
              re-scope every descendant `position: sticky` to a scrollport
              that never scrolls — breaking e.g. the banks bulk bar. Wide
              content (tables) brings its own overflow-x wrapper. */}
                <main
                  id="main-content"
                  ref={mainRef}
                  tabIndex={-1}
                  className="bo-layout__main flex-grow pt-14 outline-none focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-ring md:pt-0"
                >
                  <MovedSessionNotice />
                  {organizationSwitch.problem ? (
                    <div className="bo-layout__organization-error p-4 md:px-8">
                      <OrganizationSwitchError
                        problem={organizationSwitch.problem}
                        onDismiss={organizationSwitch.dismissProblem}
                        testId="organization-switch__error"
                      />
                    </div>
                  ) : null}
                  {/* Inside <main>, not a sibling before it: navigation moves the focus to
                  <main>, so a screen reader starts reading here and hears the warning first.
                  Outside it, reading would begin after the warning and never reach it. */}
                  <RecoveryEnrolmentGate
                    onSignOut={() => handleNavigation(Routes.HOME, "sign-out")}
                    signingOut={isLeaving}
                  >
                    <RecoveryReadinessNotice />
                    <div className="bo-layout__content mx-auto p-4 md:p-8">{children}</div>
                  </RecoveryEnrolmentGate>
                </main>
              </div>
            </div>
            <GoToPalette
              open={isGoToOpen}
              onOpenChange={setIsGoToOpen}
              destinations={destinations}
              onSelect={(path) => handleNavigation(path)}
              focusAfterSelect={() => mainRef.current}
            />
            <OrganizationSwitchDialog
              open={isOrganizationsOpen}
              onOpenChange={setIsOrganizationsOpen}
              memberships={session?.user.memberships ?? []}
              organizationSwitch={organizationSwitch}
              finalFocus={() => organizationSwitch.problem === null}
            />
          </TooltipProvider>
        </RecoveryReadinessProvider>
      </OrganizationChoiceGate>
    </RequireAuth>
  );
}
