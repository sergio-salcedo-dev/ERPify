import type { Locale } from "../domain/Locale";
import type { Messages } from "./catalogues";

// Types the translation functions against the catalogues: a key no catalogue holds is a compile error.
declare module "next-intl" {
  interface AppConfig {
    Locale: Locale;
    Messages: Messages;
  }
}
