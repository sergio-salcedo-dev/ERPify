#!/bin/sh
#
# Emits the API's OpenAPI document on stdout, in the shape `api/openapi.json` holds.
#
# WHAT IT IS DERIVED FROM
#
#   - The routes: `debug:router` under `prod`, for the reasons `tools/route-manifest/dump.sh` gives
#     — the public path is the `#[Route]` path under a per-directory prefix, and only the prod
#     router leaves out `/api/test/*`, `/api/v1/dev/*` and the profiler.
#   - A request body: the DTO the action maps with `#[MapRequestPayload]`, through the declared
#     type of each property (docblocks included) and its `#[Assert]` attributes; whether a member
#     may be left out is asked of the validator, over the value that would stand in for it.
#   - A response: the resource DTO each `return` of the action hands a shared responder, found by
#     reading the action's syntax tree and typed through the mapper it calls.
#
# `generate.php` boots no kernel. It reflects classes through the autoloader, so the `prod` in
# this script decides which ROUTES exist and nothing else.
#
# WHAT A GENERATED DOCUMENT DOES NOT PROVE
#
#   - The limits of the route manifest all carry over: dev vendor tree, this checkout's
#     environment, no host or scheme, nothing about authorisation or the edge.
#   - A derived response is the one the action's own `return`s show. Every `return` must be an
#     answer the reader recognises, so a branch that answers some other way — a collaborator's
#     method, a static factory, a helper inherited or taken from a trait, a response rewritten
#     after it is built — is refused, not skipped. What stays invisible is what happens after the
#     action returns: a listener that rewrites the response, and every header.
#   - Error statuses are not enumerated per operation: `default` is the one problem document for
#     all of them, and it stays open to the members a problem type adds.
#   - A schema is never stricter than validation and is usually looser: only constraints with an
#     exact JSON Schema keyword are translated, so a callback, a pattern, an IBAN check or a
#     `UniqueEntity` refuses payloads this document admits. A rule of the whole class is stated
#     only when it refuses `{}` and no member is required by name (`minProperties: 1`).
#   - A query parameter or header an action reads by hand off the `Request` is absent — the
#     original filename the upload route takes in its query is one.
#   - A path parameter is a string or an integer and nothing finer: not a UUID, not a range.
#   - Renaming an OPTIONAL request member breaks no build on the client: it simply stops being
#     sent. Only a required member, a response member or an excess one is a compile error there.
#   - The conformance tests build ONE instance per DTO, with every member non-null.
#   - The operations in `api/.openapi-untyped-operations` carry a path, a verb and a reason, and no
#     schema for the registered facet.
set -eu

# Captured first rather than piped: `sh` has no pipefail, so a router that cannot boot would otherwise
# reach the generator as an empty stream and be reported as "not JSON" instead of with its own error.
routes="$(php bin/console debug:router --format=json --env=prod)"

printf '%s\n' "$routes" | php tools/openapi/generate.php
