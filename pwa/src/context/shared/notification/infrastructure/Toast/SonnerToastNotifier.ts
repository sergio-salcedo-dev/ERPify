import { createElement, type ReactElement } from "react";
import { toast } from "sonner";
import type {
  ToastNotifier,
  ToastOptions,
} from "@/context/shared/notification/domain/Toast/ToastNotifier";

/**
 * Sonner-backed {@link ToastNotifier}. The only file in the app that imports
 * `sonner` for triggering toasts — swapping libraries means replacing this
 * file (and its viewport sibling {@link SonnerToaster}) only.
 */
export class SonnerToastNotifier implements ToastNotifier {
  success(message: string, options?: ToastOptions): void {
    toast.success(this.declared(message, options), this.map(options));
  }

  error(message: string, options?: ToastOptions): void {
    toast.error(this.declared(message, options), this.map(options));
  }

  info(message: string, options?: ToastOptions): void {
    toast.info(this.declared(message, options), this.map(options));
  }

  warning(message: string, options?: ToastOptions): void {
    toast.warning(this.declared(message, options), this.map(options));
  }

  dismissAll(): void {
    toast.dismiss();
  }

  private declared(text: string, options?: ToastOptions): string | ReactElement {
    return options?.lang === undefined ? text : createElement("span", { lang: options.lang }, text);
  }

  private map(
    options?: ToastOptions,
  ): { description?: string | ReactElement; duration?: number; id?: string } | undefined {
    if (!options) return undefined;
    return {
      description:
        options.description === undefined ? undefined : this.declared(options.description, options),
      duration: options.durationMs,
      id: options.id,
    };
  }
}
