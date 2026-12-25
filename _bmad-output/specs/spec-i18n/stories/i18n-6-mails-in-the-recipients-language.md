---
title: "i18n-6: Mails in the recipient's language"
type: 'feature'
created: '2026-12-25'
status: 'done'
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
- One phrase that cannot be worded sends the whole mail in another language, English first.

## Acceptance → evidence

| # | Acceptance | Evidence |
|---|---|---|
| 1 | Port in `Shared`, implemented in `Iam/Preferences` | `RecipientLocale`, `DbalRecipientLocale`, `DbalRecipientLocaleTest`; `php.lint.bounded-context` and `php.deptrac` green, both allowlists unchanged |
| 2 | Eight mails, both languages, a test per mail per locale | `mail+intl-icu.{en,es}.yaml`, 70 phrases each; `IdentityMailsInEachLanguageTest` (every variant of the Identity mails), `SecondFactorResetNoticeOrderTest` (the reset notice's whole first paragraph), `SymfonyInvitationEmailSenderTest`, `BankMailInEachLanguageTest` (both bank mails whole, subject and four fields), `PlainTextNotificationMailerTest` (dates in `en-GB` and `es-ES`, and the ones ICU refuses); `MailTranslationCoverageGateTest` |
| 3 | Resolution order; a worker run with no request | `MailLocaleTest`; `MailLanguageInTheWorkerFunctionalTest` (one tick, four owners, three stored languages and none, no request); `password_reset.feature`, with an `Accept-Language` that names the other language |
| 4 | Nothing added to an event or a message | No event or message class changed; `php.lint.persistent-transport` green |
| 5 | Named steps reachable per locale | `MailNamedStepsGateTest`, for the steps its rows list: the sentence holds the words of the screen, menu entry or button as the client's catalogue has them in that language, the client draws them, and the way in is there; an administrator may read the audit page |
| 6 | One message boundary; arguments escaped | `MailAssemblyBoundaryGateTest` green, its set unchanged; `SecurityNoticeMailerTest` (markup and ICU syntax in an argument, both languages); `RedactingMailerTest` (a line break in a subject starts no header) |
| 7 | No difference on the reset request | The lookup runs on `kernel.terminate`, after the uniform 202, in the branch that already writes a token and talks to the mail server; `RequestPasswordResetControllerTest::testTheRecipientsLanguageIsReadOnlyAfterTheUniformAnswerHasLeft` |

## Verification

On the tree merged with `main` at 87a2e828 (i18n-9):

- With the review's findings applied: `make -k php.quality.dry-run`, `make pwa.quality.dry-run` and `make shell.lint`
  -- exit 0. `make php.unit` -- exit 0, 7577 tests, 19 skipped. `make php.behat` -- exit 0, 755 scenarios. The Vitest
  files of the back office, the languages and the copy gate -- exit 0.
- Before them: `make pwa.contract.dry-run` -- exit 0; the OpenAPI document did not change.
- Not run here: the whole PWA suite (CI runs it), the production image build, a send through a real mail server, a
  reading of the mails in a mail client.

## Where the review layers ran

Blind Hunter, Edge Case Hunter and Acceptance Auditor ran on #1435 at 5b85c0d4: no GRAVE, no MAJOR. Every finding was
applied on the same pull request.
