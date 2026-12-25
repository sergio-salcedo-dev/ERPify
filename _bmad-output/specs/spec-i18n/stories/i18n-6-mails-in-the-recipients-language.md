---
title: "i18n-6: Mails in the recipient's language"
type: 'feature'
created: '2026-12-25'
status: 'in-review'
baseline_commit: 'bf8f3dae'
route: 'dispatch'
context:
  - '{project-root}/_bmad-output/specs/spec-i18n/SPEC.md'
  - '{project-root}/_bmad-output/specs/spec-i18n/locale-resolution.md'
  - '{project-root}/_bmad-output/specs/spec-i18n/catalogues-and-gates.md'
  - '{project-root}/_bmad-output/specs/spec-i18n/story-plan.md'
---

## Intent

**Problem:** Every mail is written in English, whoever receives it.

**Approach:** The sender asks for the recipient's stored language when it sends, through a `Shared` port that
`Iam/Preferences` implements, and words the mail from a catalogue held in both languages.

## Boundaries & Constraints

**Always:** the recipient's stored language, else the installation default; resolved at send time, in a request, a
command or the worker alike; a lookup that fails costs the language and never the mail.

**Never:** a locale, a person id or an address added to an event or a queued message; the language of the request that
caused the mail; an import of `Iam/Preferences` from another context; markup inside a catalogue message; an argument in
a subject.

## Decisions

Recorded in `docs/adr/i18n.md` (D11, D17) and `docs/adr/user-preferences.md` (D3), with what was discarded. All of them
are (decision by director under the owner's delegation); OQ-4 is still the owner's and option (a) is what was built.

- One enum, `Shared\I18n\Domain\Locale`; `Iam/Preferences`' own `Language` is gone. The column, its `CHECK`, the wire
  contract and the published OpenAPI document are unchanged.
- Identity's mail ports take a `MailRecipient` (person and address) in place of an address.
- The invitation and the bank notice use the installation default and look nobody up.
- One phrase that cannot be worded sends the whole mail in English.

## Acceptance → evidence

| # | Acceptance | Evidence |
|---|---|---|
| 1 | Port in `Shared`, implemented in `Iam/Preferences` | `RecipientLocale`, `DbalRecipientLocale`, `DbalRecipientLocaleTest`; `php.lint.bounded-context` and `php.deptrac` green, both allowlists unchanged |
| 2 | Eight mails, both languages, a test per mail per locale | `mail+intl-icu.{en,es}.yaml`, 69 phrases each; `IdentityMailsInEachLanguageTest` (every variant of the five Identity mails), `SymfonyInvitationEmailSenderTest`, `PlainTextNotificationMailerTest`, `SendEmailOnBankChangedTest`; `MailTranslationCoverageGateTest` |
| 3 | Resolution order; a worker run with no request | `MailLocaleTest`; `MailLanguageInTheWorkerFunctionalTest` (one tick, four owners, three stored languages and none, no request); `password_reset.feature`, with an `Accept-Language` that names the other language |
| 4 | Nothing added to an event or a message | No event or message class changed; `php.lint.persistent-transport` green |
| 5 | Named steps reachable per locale | `MailNamedStepsGateTest`: the sentence holds the words of the screen or button as the client's catalogue has them in that language, the screen draws them, and the way in is in the page the mail sends the reader to |
| 6 | One message boundary; arguments escaped | `MailAssemblyBoundaryGateTest` green, its set unchanged; `SecurityNoticeMailerTest` (markup and ICU syntax in an argument, both languages); `RedactingMailerTest` (a line break in a subject starts no header) |
| 7 | No difference on the reset request | The lookup runs on `kernel.terminate`, after the uniform 202, in the branch that already writes a token and talks to the mail server; `RequestPasswordResetControllerTest::testTheRecipientsLanguageIsReadOnlyAfterTheUniformAnswerHasLeft` |

## Verification

On the tree merged with `main` at 87a2e828 (i18n-9):

- `make -k php.quality.dry-run` -- exit 0. `make pwa.contract.dry-run` -- exit 0; the OpenAPI document did not change.
- `make php.unit` -- exit 0, 7541 tests, 19 skipped. `make php.behat` -- exit 0, 755 scenarios.
- Not run here: the PWA suites (no file under `pwa/` changed), the production image build, a send through a real mail
  server, a reading of the mails in a mail client.

## Where the review layers ran

Pending: Blind Hunter, Edge Case Hunter and Acceptance Auditor have not run.
