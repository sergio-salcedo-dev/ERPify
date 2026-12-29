---
title: 'mt-10: Realtime topics per organization'
type: 'feature'
created: '2026-12-29'
status: 'done'
baseline_commit: 'd8554ea4'
route: 'dispatch'
context:
  - '{project-root}/_bmad-output/specs/spec-multi-tenancy/SPEC.md'
  - '{project-root}/_bmad-output/specs/spec-multi-tenancy/cross-cutting.md'
  - '{project-root}/docs/adr/tenancy-model.md'
---

## Intent

**Problem:** every organization's bank changes go out on the same topics, and both authorize routes let any reader subscribe to them.

**Approach:** a topic cannot be spelled without its organization; the cookie names the session organization's topics; the publisher
takes the organization from the event and the hub refuses it anything else; the client uses the topics it is given.

## Decisions

All are (decision by director under the owner's delegation), in the memlog. No new question of who may see whose data, of
persistence or of an aggregate boundary came up. No migration.

1. `Shared/Realtime` owns the topic. A module names it (`RealtimeTopic`), and the only way to a string is `inOrganization()`. Discarded:
   a source gate over string literals alone, which reads spellings where a type refuses the mistake.
2. One publisher port, `RealtimePublisher::publish(organizationId, topics, payload)`: one organization for each update, always private.
   Discarded: a list of ready topics, where one update could name two organizations and reach both.
3. One cookie for every feed the caller may read (`RealtimeFeed`, one for each module), whichever route issues it. Discarded: a cookie name or a
   path for each feed, which the hub does not read; and reading the old cookie to add to it, which carries a stale grant forward.
4. The application's own token publishes on `urn:erpify:org:{organization}:{+topic}` and subscribes to nothing. It held `*` for both.
5. The Mercure subscription API is off. Nothing used it.
6. The routes answer 200 with their topics, by name, `{id}` left for the client to fill in. Discarded: a topic for each record asked for, which costs a request on
   every page; the organization's id in `/me` for the client to compose with, which is two places that know the shape.
7. One listener, `RealtimeCookieListener`, takes the cookie away with any answer that changes or ends the session the browser came with.
   Discarded: a call in each controller and gate, where the next one forgets it.
8. The hub admits no stream without a cookie outside development, and holds 1000 streams in all and 50 for one cookie. The client authorizes and
   opens again a stream the hub refuses. Discarded: anonymous streams, harmless only while every update is private; a limit for one address.
9. An authorize route hands its own feed to `RealtimeSubscription`, which answers its topics: a feed the cookie does not name cannot be written.

## The ten questions

1. **Topics.** `urn:erpify:org:{organizationId}:` and then `backoffice:banks`, `backoffice:bank:{id}`, `backoffice:bankaccounts`,
   `backoffice:bank:{bankId}:accounts`, `backoffice:bankaccount:{id}`. `RealtimeTopic` alone writes the prefix. The organization is
   canonical, lower case. Widening does not work: the hub delivers what the token names, whatever is asked.
2. **Private updates**, measured at the hub, A's cookie, one change of A and one of B:

   | Asked for | Received |
   | --- | --- |
   | A's topics; A's and B's together; `*`; `{+x}`; `urn:erpify:org:{o}:…` | A's |
   | B's topics; `%7B…%7D`; B's twice encoded; A's in upper case; the topics without organization | nothing |
   | no `topic` | 400 |
   | B's topics or `*`, with no cookie | 401 |

   The one other `*` was the application's own token, which decision 4 narrows. A token that publishes outside an organization gets 403.
3. **History.** The hub keeps its last 10000 updates and replays them through the same check: `earliest` with A's cookie returns A's, and
   401 with none. Another organization's traffic can push an update out of the window; the client refetches on every reopen. The
   subscription API answered 403 to A's cookie and 401 to nobody; it is off, and answers 404.
4. **What the cookie outlives.** It lives 900 s, and so does its token. An open stream ends at the token's expiry or at the hub's write limit (600 s),
   whichever is first, so nothing is received later than 15 minutes after the last authorization. Closed here: a sign-in, a sign-out, a
   sign-in withheld at the second step, and the first request of a session revoked, or of an identity whose roles, status, password or address changed, or erased.
   Left, in §7: a browser that asks nothing more, or a cookie kept on purpose, for up to those 15 minutes, the retained history included. mt-12's switch: its acceptance.
5. **Two routes, one cookie: a real defect.** The second replaced the first's topics, and a stream that reconnected went silent without an error. Decision 3.
6. **Publisher.** The organization is the event's; the payload's count and logo are read inside `OrganizationScope::within()` for it. An event that names none
   never reaches the handler: the bus sends it to `failed` and says why (mt-4).
7. **Contract.** 204 becomes 200 with `data`. An old page ignores the body, keeps its old topics, receives nothing and refetches whenever
   the stream reopens (at most every 10 minutes); it never throws. A new page against an old API finds no topics: it says so in telemetry, opens no stream and
   asks again after the re-arm delay. A page open for days re-authorizes on each reconnect, and reopens its stream when the topics changed.
8. **Rolling deploy.** The previous worker publishes on the old topics, privately. No new cookie names them, and nobody without a cookie receives a private update.
   An old cookie dies in 15 minutes, and there is one organization until mt-11. An open page of the previous release is live again once reloaded
   (`docs/deployment-guide.md`); there is no live deployment.
   **Accepted by:** nobody yet; it is the owner's to accept, and they would be accepting that such a page shows no change until then.
9. **Everything else that publishes.** Only the two handlers. FrankenPHP's hot reload has a topic of its own, public, in dev alone. `RealtimeOwnershipGateTest` refuses the
   Mercure library, `mercure_publish()` and a literal `urn:erpify:` outside `Shared/Realtime`.
10. **The hub's log** now holds an organization's id beside the record's. It names a company. §7 and `CLAUDE.md` say so.

## Acceptance criteria and their tests

| Criterion | Test |
| --- | --- |
| both routes lose their mark in G3, both handlers theirs in G4 | `TenantIsolationHarnessTest`, `php.lint.tenancy` |
| topics carry the organization | `RealtimeTopicTest`, the features of banks and accounts |
| the cookie is for the session organization's topics only, whichever route | `RealtimeSubscriptionTest` (a caller with one permission of the two included), `RealtimeAuthorizeFunctionalTest`, the harness |
| the publisher reads the organization from the event | the two handlers' tests, `RefreshRealtimeCountsItsOrganizationFunctionalTest` |
| A receives nothing when B's bank changes, at the hub | `RealtimeIsolationAtTheHubTest`: the real login, route, worker and hub |
| the application's token reaches organizations alone | `MercureHubProtocolFunctionalTest`, the hub test |
| the next topic cannot leave its organization out | the type, `RealtimeOwnershipGateTest` |
| the cookie ends with the session | `RealtimeCookieEndsWithTheSessionFunctionalTest`, `RealtimeCookieListenerTest` |
| no stream without a cookie, in production | the hub test, `RealtimeOwnershipGateTest` over the merged compose files |
| a refused, late or replaced stream comes back, and refetches once open | `useMercureRealtime.test.ts`, `BrowserMercureSubscriber.test.ts` |
| the client uses what the API returns, and survives an answer without topics | `useMercureRealtime.test.ts`, `bankRealtime.test.ts`, `bankAccountRealtime.test.ts` |
| `make pwa.quality` green | Verification |

## Falsified

| Removed | Red |
| --- | --- |
| the organization in the address | 15, the harness and both authorize routes among them |
| the lower case of the organization | `RealtimeTopicTest` |
| the other feed's topics in the cookie | `RealtimeAuthorizeFunctionalTest`, `RealtimeSubscriptionTest` |
| the permission asked for each feed | `RealtimeSubscriptionTest` |
| `private` on an update | the hub test and the handlers' |
| the topics in the cookie, for `*` | the hub test, the harness, both authorize tests |
| the narrow claim of the application's token | the hub test, `MercureHubProtocolFunctionalTest` |
| the event's organization, for another | the hub test, the handler's |
| `within()` around the payload | `RefreshRealtimeCountsItsOrganizationFunctionalTest` |
| the refusal to publish on a template | `MercureRealtimePublisherTest` |
| each of the three methods of the cookie's listener | `RealtimeCookieEndsWithTheSessionFunctionalTest`, `RealtimeCookieListenerTest` |
| the subscription API off; anonymous streams back; compatibility 7 for 8 | the hub test, each |
| the refetch on open, the pause, the retry after a transient failure, the report of no topics, the closed source told apart, the id with no place, the lower case of the id in both pages | the client's unit tests, each |
| an update of the previous release's contract at the mocked route (204) | the Playwright shard, in CI |
| the library or a literal topic outside `Shared/Realtime` | `RealtimeOwnershipGateTest` |

The listener of a refused session was first registered after the error responder, which ends the event, and did nothing: its test
found it before it was ever committed. The hub test first accepted the subscription API's refusal as well as its absence; it asks for 404 now.

## Reasoned, not run

An old page against this API and this page against an old API: from the code and the client's unit tests, no old build was run. The rolling
deploy: the old worker's publish is reproduced at the hub, the old image was not run.

## Known limits, and where each is recorded

- Up to 15 minutes of updates after a right ends in another browser: `PRODUCTION_SECURITY_CHECKLIST.md` §7, pending the owner's acceptance.
- The hub logs an organization's id: §7, the existing entry.
- One signed-in person can use up the hub's 1000 streams with many cookies. It costs others their live updates, never data.

## Verification

| Check | Exit | Result |
| --- | --- | --- |
| `make php.unit` (whole) | 0 | 8633 tests, 101903 assertions, 19 skipped |
| `make php.behat` (whole) | 0 | 779 scenarios |
| `make php.stan`, `make php.lint.openapi` | 0 | |
| `make -k php.quality`, then `make -k php.quality.dry-run` | 2, 2 | one red in each, `composer.check.missing-deps`: this container has no `apcu`. Every other member green; the packages the new code imports were checked by hand in `composer.json` |
| `npx vitest run` | 0 | 416 files, 4154 tests, 1 skipped |
| `lint`, `lint:graph`, `typecheck`, `format` in `pwa/` | 0 | the members of `make pwa.quality`, run on the host |
| `make pwa.contract.dry-run`, `make secrets.scan`, `make secrets.scan.diff` | 0 | |

All after the review fixes. With main at `b107bed0` merged: `php.unit`, `php.behat`, `php.quality.dry-run`, the contract and the secret scans. The rest with main at `23d8b8c8`.
Not run locally: Playwright, which needs the page and the API on one origin (CI runs it), and the production image.

## Where the review layers ran

Blind, edge case, acceptance and the adversarial pass ran over pull request #1475 at `e6201320`, outside this branch. None found a way for one
organization to hear another. Their 17 findings are applied in the same pull request.
