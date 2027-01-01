import Link from "next/link";
import { useTranslations } from "next-intl";
import { Logo } from "@/components/erpify";
import { Routes } from "@/context/shared/routing/domain/Routes";

export function Footer() {
  const t = useTranslations("landing");
  const footerLinks = [
    { name: t("footer.privacy"), href: "#" },
    { name: t("footer.terms"), href: "#" },
    { name: t("footer.contact"), href: "#" },
  ];

  return (
    <footer className="footer bg-card border-t border-border py-12">
      <div className="footer__container max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
        <div className="footer__inner flex flex-col md:flex-row justify-between items-center gap-8">
          <Logo
            href="/"
            variant="badge"
            size="lg"
            className="footer__logo"
            iconClassName="footer__logo-icon"
            textClassName="footer__logo-text"
          />
          <div className="footer__links flex flex-wrap justify-center gap-x-6 gap-y-2 text-muted-foreground font-medium">
            {footerLinks.map((link) => (
              <a
                key={link.name}
                href={link.href}
                className="footer__link inline-flex items-center any-pointer-coarse:min-h-11 hover:text-primary"
              >
                {link.name}
              </a>
            ))}
            <Link
              href={Routes.STATUS}
              className="footer__link inline-flex items-center any-pointer-coarse:min-h-11 hover:text-primary"
              data-testid="footer__link-status"
            >
              {t("footer.status")}
            </Link>
          </div>
          <p className="footer__copyright text-muted-foreground text-sm">{t("footer.copyright")}</p>
        </div>
      </div>
    </footer>
  );
}
