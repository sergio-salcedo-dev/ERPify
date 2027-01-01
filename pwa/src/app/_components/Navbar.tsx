import { useEffect, useId, useRef, useState } from "react";
import { Menu, X, Wrench } from "lucide-react";
import Link from "next/link";
import { useTranslations } from "next-intl";
import { LanguageSwitcher, Logo, ThemeToggle } from "@/components/erpify";
import { Button } from "@/components/ui/button";
import { useSession } from "@/context/shared/access/application/useSession";
import { AuthStatus } from "@/context/shared/access/infrastructure/ui";
import { isDevToolsAvailable } from "@/context/shared/dev-tools/domain/isDevToolsAvailable";
import { safeHref } from "@/context/shared/navigation/domain/safeHref";
import { Routes } from "@/context/shared/routing/domain/Routes";
import { SessionUnavailableNotice } from "./SessionUnavailableNotice";

interface NavbarProps {
  goToBackoffice: () => void;
}

export function Navbar({ goToBackoffice }: Readonly<NavbarProps>) {
  const t = useTranslations("landing");
  const [isMenuOpen, setIsMenuOpen] = useState(false);
  const menuId = useId();
  const toggleRef = useRef<HTMLButtonElement>(null);
  useEffect(() => {
    if (!isMenuOpen) return;
    const closeOnEscape = (event: KeyboardEvent): void => {
      if (event.key !== "Escape" || event.defaultPrevented) return;
      toggleRef.current?.focus();
      setIsMenuOpen(false);
    };
    globalThis.document.addEventListener("keydown", closeOnEscape);
    return () => globalThis.document.removeEventListener("keydown", closeOnEscape);
  }, [isMenuOpen]);
  const showDevTools = isDevToolsAvailable();
  const { status } = useSession();
  // "Sign in" is offered only once the session is known not to be an active one. While
  // hydrating it stays hidden, so an authenticated visitor never sees it flash on load.
  const showSignIn = status === AuthStatus.UNAUTHENTICATED;
  // `unavailable` means the server cannot tell whether anyone is signed in, and both entries
  // lead through the same outage: the sign-in form would be refused, and the back office
  // would bounce straight to the maintenance page. Neither is offered; a notice with a
  // retry takes their place, so the visitor is told why and is not left without a way back.
  const sessionUnavailable = status === AuthStatus.UNAVAILABLE;
  const showBackoffice = !sessionUnavailable;

  return (
    <nav
      className="navbar bg-card border-b border-border sticky top-0 z-50"
      data-session-status={status}
    >
      <div className="navbar__container max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
        <div className="navbar__inner flex justify-between gap-4 h-16 items-center">
          <Logo
            href={safeHref(Routes.HOME)}
            variant="badge"
            size="lg"
            className="navbar__logo"
            textClassName="navbar__logo-text"
            iconClassName="navbar__logo-icon"
          />

          {/* Desktop Menu */}
          <div className="navbar__menu hidden md:flex items-center space-x-4 lg:space-x-8">
            <Link
              href={safeHref(Routes.STATUS)}
              className="navbar__link text-muted-foreground hover:text-primary font-medium transition-colors"
              data-testid="navbar__link-status"
            >
              {t("navbar.status")}
            </Link>

            {showDevTools ? (
              <Link
                href={safeHref(Routes.DEV_TOOLS)}
                className="navbar__link navbar__link--dev-tools text-warning-strong hover:text-warning-strong/80 font-medium transition-colors inline-flex items-center gap-1.5"
                title={t("navbar.devToolsHint")}
                data-testid="navbar__dev-tools-link"
              >
                <Wrench className="w-4 h-4" aria-hidden="true" />
                {t("navbar.devTools")}
              </Link>
            ) : null}

            <LanguageSwitcher testId="navbar__language" className="navbar__language" />
            <ThemeToggle testId="navbar__theme" className="navbar__theme" />

            {showSignIn ? (
              <Link
                href={safeHref(Routes.LOGIN)}
                className="navbar__link navbar__link--login text-foreground hover:text-primary font-medium transition-colors"
                data-testid="navbar__link-login"
              >
                {t("navbar.signIn")}
              </Link>
            ) : null}
            {status === AuthStatus.HYDRATING ? (
              // Holds the slot "Sign in" may take once the session resolves, so the items
              // beside it do not shift sideways when it appears for an anonymous visitor.
              <span
                aria-hidden="true"
                className="navbar__link navbar__link--login invisible font-medium"
              >
                {t("navbar.signIn")}
              </span>
            ) : null}

            {sessionUnavailable ? (
              <SessionUnavailableNotice
                testId="navbar__session-unavailable"
                retryTestId="navbar__session-unavailable-retry"
              />
            ) : null}

            {showBackoffice ? (
              <Button
                onClick={goToBackoffice}
                size="default"
                className="navbar__button rounded-full"
                data-testid="navbar__go-to-backoffice-button"
              >
                {t("navbar.backOffice")}
              </Button>
            ) : null}
          </div>

          {/* Mobile Menu Button */}
          <div className="navbar__mobile-toggle md:hidden flex items-center gap-1">
            <ThemeToggle testId="navbar__theme--mobile" className="navbar__theme--mobile" />
            <button
              ref={toggleRef}
              type="button"
              aria-expanded={isMenuOpen}
              aria-controls={isMenuOpen ? menuId : undefined}
              onClick={() => setIsMenuOpen(!isMenuOpen)}
              className="inline-flex items-center justify-center any-pointer-coarse:size-11 p-2 text-muted-foreground"
              aria-label={isMenuOpen ? t("navbar.close") : t("navbar.open")}
              data-testid="navbar__mobile-menu-toggle"
            >
              {isMenuOpen ? <X /> : <Menu />}
            </button>
          </div>
        </div>
      </div>

      {/* Mobile Menu */}
      {isMenuOpen && (
        <div
          id={menuId}
          className="navbar__mobile-menu md:hidden bg-card border-b border-border px-4 pt-2 pb-6 space-y-4 animate-in fade-in-0 slide-in-from-top-2 duration-200"
        >
          <Link
            href={safeHref(Routes.STATUS)}
            className="navbar__link flex items-center any-pointer-coarse:min-h-11 text-muted-foreground font-medium"
            data-testid="navbar__link-status--mobile"
          >
            {t("navbar.status")}
          </Link>
          {showDevTools ? (
            <Link
              href={safeHref(Routes.DEV_TOOLS)}
              className="navbar__link navbar__link--dev-tools text-warning-strong hover:text-warning-strong/80 font-medium flex items-center any-pointer-coarse:min-h-11 gap-1.5"
              title={t("navbar.devToolsHint")}
              data-testid="navbar__mobile-dev-tools-link"
            >
              <Wrench className="w-4 h-4" aria-hidden="true" />
              {t("navbar.devTools")}
            </Link>
          ) : null}
          {showSignIn ? (
            <Link
              href={safeHref(Routes.LOGIN)}
              className="navbar__link navbar__link--login flex items-center any-pointer-coarse:min-h-11 text-foreground font-medium"
              data-testid="navbar__link-login--mobile"
            >
              {t("navbar.signIn")}
            </Link>
          ) : null}
          {sessionUnavailable ? (
            <SessionUnavailableNotice
              testId="navbar__session-unavailable--mobile"
              retryTestId="navbar__session-unavailable-retry--mobile"
              className="flex-wrap"
            />
          ) : null}
          <LanguageSwitcher
            testId="navbar__language--mobile"
            className="navbar__language--mobile"
          />
          {showBackoffice ? (
            <Button
              onClick={goToBackoffice}
              size="lg"
              className="navbar__button w-full rounded-xl"
              data-testid="navbar__go-to-backoffice-button--mobile"
            >
              {t("navbar.backOffice")}
            </Button>
          ) : null}
        </div>
      )}
    </nav>
  );
}
