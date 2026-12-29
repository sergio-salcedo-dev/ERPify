---
title: 'mt-10: Realtime topics per organization'
type: 'feature'
created: '2026-12-29'
status: 'in-progress'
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
7. Sign-in and a refused session clear the cookie, as sign-out does.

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
   | B's topics or `*`, with no cookie | nothing |

   The one other `*` was the application's own token, which decision 4 narrows. A token that publishes outside an organization gets 403.
3. **History.** The hub keeps its last 10000 updates and replays them through the same check: `earliest` with A's cookie returns A's, and
   nothing with none. Another organization's traffic can push an update out of the window; the client refetches on every reopen. The
   subscription API answers 403 to A's cookie and 401 to nobody, and is now off.
4. **What the cookie outlives.** It lives 900 s, and so does its token. An open stream ends at the token's expiry or at the hub's write limit (600 s),
   whichever is first, so nothing is received later than 15 minutes after the last authorization. Closed here: sign-in and a refused session clear it.
   Left, in §7: a role or a membership removed, and a session revoked from another browser, for up to those 15 minutes. mt-12's switch: its acceptance.
5. **Two routes, one cookie: a real defect.** The second replaced the first's topics, and a stream that reconnected went silent without an error. Decision 3.
6. **Publisher.** The organization is the event's; the payload's count and logo are read inside `OrganizationScope::within()` for it. An event that names none
   never reaches the handler: the bus sends it to `failed` and says why (mt-4).
7. **Contract.** 204 becomes 200 with `data`. An old page ignores the body, keeps its old topics, receives nothing and refetches whenever
   the stream reopens (at most every 10 minutes); it never throws. A new page against an old API finds no topics: it says so in telemetry, opens no stream and
   asks again after the re-arm delay. A page open for days re-authorizes on each reconnect, and reopens its stream when the topics changed.
8. **Rolling deploy.** The previous worker publishes on the old topics, privately. No new cookie names them, and nobody without a cookie receives a private update.
   An old cookie dies in 15 minutes, and there is one organization until mt-11.
9. **Everything else that publishes.** Only the two handlers. FrankenPHP's hot reload has a topic of its own, public, in dev alone. `RealtimeOwnershipGateTest` refuses the
   Mercure library, `mercure_publish()` and a literal `urn:erpify:` outside `Shared/Realtime`.
10. **The hub's log** now holds an organization's id beside the record's. It names a company. §7 and `CLAUDE.md` say so.

## Acceptance criteria and their tests

| Criterion | Test |
| --- | --- |
| both routes lose their mark in G3, both handlers theirs in G4 | `TenantIsolationHarnessTest`, `php.lint.tenancy` |
| topics carry the organization | `RealtimeTopicTest`, the features of banks and accounts |
| the cookie is for the session organization's topics only, whichever route | `RealtimeSubscriptionTest`, `RealtimeAuthorizeFunctionalTest`, the harness |
| the publisher reads the organization from the event | the two handlers' tests, `RefreshRealtimeCountsItsOrganizationFunctionalTest` |
| A receives nothing when B's bank changes, at the hub | `RealtimeIsolationAtTheHubTest`: the real login, route, worker and hub |
| the application's token reaches organizations alone | `MercureHubProtocolFunctionalTest`, the hub test |
| the next topic cannot leave its organization out | the type, `RealtimeOwnershipGateTest` |
| sign-in and a refused session clear the cookie | `RealtimeCookieEndsWithTheSessionFunctionalTest` |
| the client uses what the API returns, and survives an answer without topics | `useMercureRealtime.test.ts`, `bankRealtime.test.ts`, `bankAccountRealtime.test.ts` |
| `make pwa.quality` green | Verification |
