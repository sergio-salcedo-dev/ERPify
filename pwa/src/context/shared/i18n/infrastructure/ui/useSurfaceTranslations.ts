"use client";

import { createTranslator, type useTranslations } from "next-intl";
import componentsEn from "../../../../../../messages/en/components.json";
import historyEn from "../../../../../../messages/en/history.json";
import validationEn from "../../../../../../messages/en/validation.json";
import componentsEs from "../../../../../../messages/es/components.json";
import historyEs from "../../../../../../messages/es/history.json";
import validationEs from "../../../../../../messages/es/validation.json";
import { Locale } from "../../domain/Locale";
import { useSurfaceLocale } from "./surfaceLocale";

/** The namespaces whose copy a surface in either language can mount, so both languages travel with it. */
type SharedNamespace = "components" | "history" | "validation";

type SharedTranslators = {
  readonly [Namespace in SharedNamespace]: ReturnType<typeof useTranslations<Namespace>>;
};

const EN = { components: componentsEn, history: historyEn, validation: validationEn };
const ES = { components: componentsEs, history: historyEs, validation: validationEs };

/** Built once per language, so a translator keeps its identity across renders. */
const TRANSLATORS: Readonly<Record<Locale, SharedTranslators>> = {
  [Locale.EN]: {
    components: createTranslator({ locale: Locale.EN, messages: EN, namespace: "components" }),
    history: createTranslator({ locale: Locale.EN, messages: EN, namespace: "history" }),
    validation: createTranslator({ locale: Locale.EN, messages: EN, namespace: "validation" }),
  },
  [Locale.ES]: {
    components: createTranslator({ locale: Locale.ES, messages: ES, namespace: "components" }),
    history: createTranslator({ locale: Locale.ES, messages: ES, namespace: "history" }),
    validation: createTranslator({ locale: Locale.ES, messages: ES, namespace: "validation" }),
  },
};

/**
 * The copy a shared piece owns, in the language of the surface that mounts it — the same language its dates
 * and numbers are written in. A piece only the reader's language reaches uses `useTranslations` instead.
 *
 * `useTranslations` cannot serve here: it answers in the reader's language whatever the surface declares, so
 * a Spanish button would sit in a page written in English.
 */
export function useSurfaceTranslations<Namespace extends SharedNamespace>(
  namespace: Namespace,
): SharedTranslators[Namespace] {
  return TRANSLATORS[useSurfaceLocale()][namespace];
}
