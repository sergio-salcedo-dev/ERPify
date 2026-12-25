import { useTranslations } from "next-intl";
import { LanguageSwitcher } from "@/components/erpify";
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from "@/components/ui/card";

/** The language of the application, with the same control the sign-in pages and the shell offer. */
export function LanguageSettings() {
  const t = useTranslations("preferences");
  return (
    <Card className="profile-settings__language" data-testid="profile-settings__language">
      <CardHeader>
        <CardTitle>{t("language.title")}</CardTitle>
        <CardDescription>{t("language.description")}</CardDescription>
      </CardHeader>
      <CardContent>
        <LanguageSwitcher testId="profile-settings__language-switcher" />
      </CardContent>
    </Card>
  );
}
