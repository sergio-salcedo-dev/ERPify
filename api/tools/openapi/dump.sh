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
#     type of each property (docblocks included), its constructor default and its `#[Assert]`
#     attributes.
#   - A response: the resource DTO the action hands a shared responder, found by reading the
#     action's syntax tree and typed through the mapper it calls.
#
# `generate.php` boots no kernel. It reflects classes through the autoloader, so the `prod` in
# this script decides which ROUTES exist and nothing else.
#
# WHAT A GENERATED DOCUMENT DOES NOT PROVE
#
#   - The limits of the route manifest all carry over: dev vendor tree, this checkout's
#     environment, no host or scheme, nothing about authorisation or the edge.
#   - A derived response is the one the syntax shows. A listener that rewrites the response, a
#     branch that returns through a collaborator not named `…Responder`, and every header are
#     invisible. Error statuses are not enumerated per operation: `default` is the one problem
#     document for all of them.
#   - A schema is never stricter than validation and is usually looser: only constraints with an
#     exact JSON Schema keyword are translated, so a callback, an IBAN check or a `UniqueEntity`
#     refuses payloads this document admits.
#   - A query parameter or header an action reads by hand off the `Request` is absent.
#   - The operations in `api/.openapi-untyped-operations` carry a path, a verb and a reason, and no
#     schema for the registered facet.
set -eu

php bin/console debug:router --format=json --env=prod | php tools/openapi/generate.php
