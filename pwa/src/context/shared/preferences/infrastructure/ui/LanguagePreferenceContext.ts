"use client";

import { createContext } from "react";
import type { Locale } from "@/context/shared/i18n/domain/Locale";

export const LanguagePreferenceContext = createContext<((language: Locale) => void) | null>(null);
