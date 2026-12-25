<?php

declare(strict_types=1);

namespace Erpify\Shared\Mailer\Infrastructure;

use Erpify\Shared\I18n\Domain\Locale;

/**
 * The shared HTML chrome of every security email: doctype, dark-mode-aware styles, the centred wrapper and the
 * system font stack, plus the one escaping helper untrusted values must pass through. It exists in exactly one
 * place because it carries a security control (the escape) and a UX contract (banking-grade, dark-mode,
 * the body's own language on the root), and a scaffold copied per sender would lose one of them unseen.
 * Senders render only their inner paragraphs and delegate the envelope here.
 */
final readonly class BulletproofEmailChrome
{
    public function render(string $innerHtml, Locale $locale): string
    {
        return <<<HTML
            <!doctype html>
            <html lang="{$locale->value}">
            <head>
            <meta charset="utf-8">
            <meta name="viewport" content="width=device-width, initial-scale=1">
            <style>
              @media (prefers-color-scheme: dark) {
                body { background:#0b0f19 !important; color:#e5e7eb !important; }
                .erpify-btn { background:#6c9bff !important; }
              }
            </style>
            </head>
            <body style="margin:0;padding:24px;background:#f4f5f7;color:#111827;
                         font-family:-apple-system,system-ui,'Segoe UI',Roboto,sans-serif;">
              <div style="max-width:520px;margin:0 auto;">
                {$innerHtml}
              </div>
            </body>
            </html>
            HTML;
    }

    /**
     * The single escaping point of every value a sender interpolates into its inner HTML: the tokenised link, and
     * each worded phrase whole, so an argument inside one is escaped in every language.
     */
    public function escape(string $value): string
    {
        return \htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
