# =============================================================================
# PHP linters and static analysis (one canonical target each).
# =============================================================================

# Per-tool targets are flat: php.<tool>[.<mode>].

## —— PHPStan ——————————————————————————————————————————————————————————————
php.stan: ## PHPStan analyse; pass c= for extra args
	@$(PHP_TEST) vendor/bin/phpstan analyse --configuration=tools/phpstan/phpstan.neon --memory-limit=1G $(c)

php.stan.baseline: ## Regenerate PHPStan baseline
	@$(PHP_TEST) vendor/bin/phpstan analyse --configuration=tools/phpstan/phpstan.neon --generate-baseline --memory-limit=1G

## —— Rector ———————————————————————————————————————————————————————————————
php.rector: ## Rector apply; pass c= for extra args
	@$(PHP) vendor/bin/rector process --config=tools/rector/rector.php  $(c)

# Rector caches a verdict per file and never rechecks the file's callers, so an apply run that narrows a return
# type leaves those callers cached as clean: a dry run over that cache exits 0 where CI, which starts cold, exits 2.
# Clearing it makes the local verdict CI's own, and costs a full pass every time (about 49 s measured) where a warm
# one takes seconds. Safe under the sweep's -j4: the cache directory belongs to Rector alone, this is the sweep's only
# Rector member, and only its main process clears, never its workers.
php.rector.dry-run: ## Rector dry-run on a cleared cache, as CI runs it; pass c= for extra args
	@$(PHP) vendor/bin/rector process --config=tools/rector/rector.php --dry-run --clear-cache $(c)

## —— PHP-CS-Fixer —————————————————————————————————————————————————————————

# Cache location is owned by the config (`setCacheFile`) — do not pass
# `--cache-file` here or it will override the config and scatter cache files.
php.cs-fixer: ## PHP-CS-Fixer apply; pass c= for extra args
	@$(PHP) vendor/bin/php-cs-fixer fix --config=tools/ecs/.php-cs-fixer.dist.php $(c)

php.cs-fixer.dry-run: ## PHP-CS-Fixer check only; pass c= for extra args
	@$(PHP) vendor/bin/php-cs-fixer fix --config=tools/ecs/.php-cs-fixer.dist.php --dry-run --diff $(c)

## —— PHP Mess Detector ————————————————————————————————————————————————————————————————

# memory_limit=1G: PDepend holds the syntax tree of every file at once, which the image's 256M no longer fits.
php.md: ## PHPMD code smell check; pass c= for extra args
	$(PHP_TEST) php -d memory_limit=1G -d error_reporting='E_ALL & ~E_DEPRECATED' \
		tools/phpmd/phpmd.phar \
		bin,config,src,tests,tools,public \
		ansi tools/phpmd/phpmd.xml $(c)

## —— PHP Code Sniffer (PHPCS / PHPCBF) ——————————————————————————————————————————————————————

php.cs: ## PHPCBF (apply fixes) ; pass c= for extra args
	@$(PHP_TEST) sh -c 'vendor/bin/phpcbf --standard=tools/phpcs/phpcs.xml $(c) src tests; s=$$?; [ $$s -le 2 ]'

php.cs.dry-run: ## PHPCS (check only); pass c= for extra args
	@$(PHP_TEST) vendor/bin/phpcs --standard=tools/phpcs/phpcs.xml src tests $(c)

## —— Gherkinlint ——————————————————————————————————————————————————————————

GHERKINLINT := cd tools/gherkinlint && php -d error_reporting='E_ALL & ~E_DEPRECATED' ../../vendor/bin/gherkinlint

php.gherkin: ## Gherkinlint
	@$(PHP_TEST) sh -c "$(GHERKINLINT) --ansi lint ../../features/"

php.gherkin.rules: ## Gherkinlint rules
	@$(PHP_TEST) sh -c "$(GHERKINLINT) rules"

## —— yaml-lint ——————————————————————————————————————————————————————————

# `--parse-tags` is not a relaxation: without it the linter refuses `!tagged_iterator`, a tag the framework
# itself defines and `config/services.yaml` has used for as long as the projector and person-reference
# iterators have existed. So this target was RED on a clean tree, which is what a target nobody runs looks
# like. Syntax checking is unchanged; what stops is rejecting a construct the container understands.
#
# Repairing it was only half: a target that is a member of no aggregate is still a target nobody runs, and
# the false red was what had made that invisible. It now joins `php.quality` and `php.quality.dry-run`
# beside `php.lint.doctrine`, which shares its one constraint — both boot the kernel and so need the stack —
# so a malformed `config/*.yaml` is caught by CI rather than by whoever next compiles the container.
php.lint.yaml: ## yaml-lint
	@$(PHP_TEST) bin/console lint:yaml config --parse-tags

## —— Doctrine schema validation ——————————————————————————————————————————
# Catches drift between the ORM mapping (entities) and the database schema:
#   - missing / extra columns and indexes
#   - wrong column types
#   - association mappings that reference unmapped classes (e.g. an interface
#     accidentally passed as `repositoryClass`)
# `--skip-sync` skips the "schema is in sync" half so a clean dev DB with no
# pending migrations still surfaces mapping-only issues; the migrations themselves
# are the source of truth for schema sync, gated by `make db.status`.
php.lint.doctrine: ## Doctrine ORM mapping validation
	@$(PHP_TEST) bin/console doctrine:schema:validate --skip-sync --no-interaction

## —— Error-contract drift gate ————————————————————————————————————————————

# Fails CI if a controller catches and
# responds with `new JsonResponse(...)` (skipping `api/.error-contract-allowlist`),
# or if any marker exception at any depth under `api/src/Shared/ErrorContract/Domain/Exception/`
# is not cited in `docs/api-error-contract.md`. The second half is a state invariant over the
# directory tree, not a diff, so it needs no git context inside the container — the doc reaches
# it through the read-only `docs/` bind mount declared in `compose.dev.yaml`.
php.lint.error-contract: ## Error-contract drift gate
	@$(PHP_TEST) bin/phpunit --filter=ErrorContractGateTest

## —— Bounded-context isolation gate ————————————————————————————————————————

# Fails CI (Level 1) when a business context imports another context's
# `Domain\`/`Application\` namespace — injecting a foreign repository or knowing
# its domain internals (skipping `api/.bounded-context-allowlist`). Cross-context
# Doctrine FKs (Level 2) are printed to STDERR as warnings, never blocking.
# Rule: docs/rules/database.md#bounded-context-data-isolation-modular-monolith.
php.lint.bounded-context: ## Bounded-context isolation gate
	@$(PHP_TEST) bin/phpunit --filter=BoundedContextGateTest

## —— Composer stability gate ———————————————————————————————————————————————

# Fails CI when anything in composer.json `require` admits a non-stable version — a branch
# constraint (`dev-main`, `0.4.x-dev`) or an @-stability flag. `minimum-stability: stable` does
# not enforce this: a per-package flag overrides it silently and Composer records the override in
# composer.lock's `stability-flags`, where nobody looks. `require-dev` is exempt by design (a tool
# that never ships cannot put unreviewed code in front of a customer). Rule: api/CLAUDE.md.
php.lint.composer-stability: ## Composer stability gate (nothing shipped tracks a branch)
	@$(PHP_TEST) bin/phpunit --filter=ComposerStabilityGateTest

## —— Application-layer framework-seam gate ————————————————————————————————

# Fails CI when a file under */Application/ reaches a framework seam by importing the framework type
# instead of its port: Symfony\Component\Messenger\MessageBusInterface instead of
# Erpify\Shared\Event\Domain\EventBus, or the Doctrine manager family (ORM\EntityManagerInterface,
# ORM\EntityManager, Persistence\ManagerRegistry, Persistence\ObjectManager) instead of
# Erpify\Shared\Persistence\Application\TransactionManager (skipping api/.event-dispatch-allowlist).
# ADRs: docs/adr/event-driven-architecture.md, docs/adr/external-dependencies-in-domain.md.
#
# Defence in depth, not the only reader: php.deptrac already refuses Vendor.Doctrine and
# Vendor.Symfony from every *.Application ruleset it declares. What it cannot refuse is a context
# it has no layer for — its collectors are one directory per REGISTERED module — so a use case in a
# module nobody added to deptrac.yaml is covered here from the day the directory exists. This gate
# reads the import, deptrac reads the dependency; the class docblock records where each is blind.
php.lint.event-bus: ## Application-layer framework-seam gate
	@$(PHP_TEST) bin/phpunit --filter=EventDispatchGateTest

## —— ORM sort-direction gate ——————————————————————————————————————————————

# Fails CI when an ORM query builder is handed a string as its sort direction. doctrine/orm 3.7
# deprecated the 'ASC'/'DESC' string and 4 removes it, where a survivor is a TypeError rather than a
# notice. Nothing else reads this: failOnDeprecation is the only detector, the Behat lane has none,
# PHPStan sees a signature that still accepts `string`, and doctrine/deprecations dedupes BY LINK, so
# one process reports at most one such site however many are live — measured at one reported against
# eleven. Callers of DBAL's query builder are exempt by import, because its signature still takes the
# string; the gate's second assertion refuses a file importing both, which is what keeps that
# exemption from covering an ORM call.
php.lint.orm-sort-direction: ## ORM sort-direction gate (no string passed to orderBy/addOrderBy)
	@$(PHP_TEST) bin/phpunit --filter=OrmSortDirectionGateTest

# Every Problem Details `type` the API mints has one Spanish title in translations/, every sentence a validation
# failure is written from has a Spanish one there or in the validator's own catalogue, every phrase a mail names is in
# the mail catalogue of both languages with the arguments the code passes, and no entry is an orphan. At runtime any
# gap degrades to English with a warning, so nothing else reds. Whether a sentence is a good translation, or true of
# every failure sharing the type, is review's.
php.lint.translation-coverage: ## Translation coverage gate (every problem type, validation message and mail phrase is worded in both languages)
	@$(PHP_TEST) bin/phpunit --filter='(TranslationCoverage|ValidationMessage(Coverage|Source))GateTest'

## —— Person-resource erasure gate ——————————————————————————————————————————

# Fails CI when an audit `resource_type` reaches the code without being classified in
# api/.audit-resource-types as person-denoting or not, when a type declared `person` names an erasure
# use case that does not wire AuditResourceAnonymiser, or when it names no acceptance scenario that
# seeds a row of the type and asserts none survives. GDPR erasure of the resource axis is the owning
# context's job (docs/adr/audit-activity-log.md D4), so the classification must be a declared decision
# rather than something a new type can skip silently.
#
# The filter is a COMMON PREFIX, not a class name: the gate is three classes (the assertions over the real
# tree, plus the falsifiability of the registry rules and of the witness rule), and a filter naming one of
# them would leave the others outside the named boundary — reporting a broken rule as "PHPUnit" instead of
# as this gate. A fourth class has to keep the prefix or nothing selects it.
php.lint.audit-resource: ## Person-resource erasure classification gate
	@$(PHP_TEST) bin/phpunit --filter='PersonResourceErasure.*GateTest'

## —— Audit erasure-evidence action gate —————————————————————————————————————

# Fails CI when an audit action declared as a constant on an AuditLogger collaborator carries no line in
# api/.audit-evidence-actions, when a classified token no longer exists in src, or when the registry's
# `evidence` half disagrees in either direction with AuditErasureEvidence::ACTIONS — the closed set the
# retention prune binds. Evidence may not expire before the thing it attests: an erasure-evidence row taken
# by the prune turns every correctly-shredded subject into a permanent reported divergence.
#
# Centralising the two literals already made a DRIFTED token impossible. This is the other direction — a
# MISSING member, which fails toward deletion and which nothing detected.
#
# Two classes — the assertions over the real tree, and the falsifiability of the rules against synthetic
# input — and each is selected BY NAME in its own run. A common prefix would keep both under this target
# while going green on a strict subset: rename or delete one and the other still matches, the suite is
# non-empty, and the target reports success with half the boundary gone. One filter per class makes a
# vanished class an empty suite, which `failOnEmptyTestSuite` turns into exit 1.
#
# A third class rides here because it guards the reconciler's other input: the keystore tombstones it leaves out.
# A `credential-retired` key on a second-factor scope owes no erasure evidence, so CredentialRetiredDestroyReasonGateTest
# pins the files that may write that label (the factor's disable, and the reconciler that reads it).
php.lint.audit-evidence: ## Audit erasure-evidence action classification gate
	@$(PHP_TEST) bin/phpunit --filter=AuditEvidenceActionRegistryGateTest
	@$(PHP_TEST) bin/phpunit --filter=AuditEvidenceActionRulesGateTest
	@$(PHP_TEST) bin/phpunit --filter=CredentialRetiredDestroyReasonGateTest

## —— Persistent-transport policy gate ——————————————————————————————————————

# Fails CI when a domain event whose AGGREGATE is a natural person is reachable from a
# framework.messenger.routing key — or an #[AsMessage] attribute — on any transport but `sync`, and
# when an aggregate type declared in src has no line in api/.persistent-transport-policy. `async` and
# `failed` are Doctrine tables no erasure path touches — `async` unbounded, `failed` swept at 30 days —
# so a queued person aggregate id outlives the erasure the application confirmed to the subject.
#
# The same target checks, at build time, the publish guard's sender invariant: every DomainEvent in src,
# under every environment's routing and its #[AsMessage] attributes, reaches only `async` or `sync`
# (PersistentTransportRoutingShapeGateTest). And it holds the tripwire on ImageDeletionRequested (#872): a file
# under src that creates that event reds until it is registered beside the use case publishing it and that use
# case's functional test (ImageDeletionRequestedPublisherGateTest).
#
# The gate is four classes and each is selected BY NAME, in its own run. A common prefix keeps all four under
# this target but goes green on a strict subset: rename or delete one class and the others still match, the
# suite is non-empty, and the target reports success with part of the boundary gone. One filter per class makes
# a vanished class an empty suite, which `failOnEmptyTestSuite` turns into exit 1 — so the count is pinned by
# construction rather than by a number somebody has to remember to update.
php.lint.persistent-transport: php.lint.prod-container ## Persistent-transport policy, publish sender invariant and ImageDeletionRequested publisher tripwire
	@$(PHP_TEST) bin/phpunit --filter=PersistentTransportPolicyGateTest
	@$(PHP_TEST) bin/phpunit --filter=ProjectedEventsAreRoutedGateTest
	@$(PHP_TEST) bin/phpunit --filter=PersistentTransportRoutingShapeGateTest
	@$(PHP_TEST) bin/phpunit --filter=AsyncTransportBootAssertionGateTest
	@$(PHP_TEST) bin/phpunit --filter=ImageDeletionRequestedPublisherGateTest
	@out="$$($(PHP_PROD_CAPTURE) php bin/console event:transport:assert-transactional --no-interaction 2>&1)" || { \
		printf '%s\n' "$$out" >&2; \
		echo "✗ php.lint.persistent-transport: the production kernel does not resolve async to the Doctrine transport on the application connection" >&2; \
		exit 1; \
	}

## —— Person-reference erasure gate —————————————————————————————————————————

# Fails CI when an entity declares a Types::GUID column that api/.person-reference-policy does not
# classify, when a line there matches no column any more, when a column classified as a person
# reference names a file that does not erase it, or when a #[PersonSubjectReference] on a property
# disagrees with that line. Cross-context references are by id with NO physical foreign key, so
# nothing removes a person's id from a foreign table when their identity is deleted — the obligation
# is distributed, and every context that comes to touch a person mints another one of these columns.
#
# It also fails when a person reference has no source in the detective control that verifies the row is
# GONE (and when a source covers a key the registry does not carry, or two sources cover one key): the
# checks above prove the erasure is WRITTEN, never that it happened.
#
# The gate is four classes — for each half, the assertions over the real tree plus the falsifiability of the
# rules they assert — and each is selected BY NAME, in its own run, for the reason spelled out at the sibling
# target above: a common prefix cannot tell "all four ran" from "one of them is gone". Note the names nest
# (`PersonReference…` is a prefix of `PersonReferenceSource…`), so the filters are anchored by being exact
# class names and each one's selection is verified with `--list-tests`, never assumed.
php.lint.person-reference: ## Person-reference erasure-owner + detective-coverage gate
	@$(PHP_TEST) bin/phpunit --filter=PersonReferenceGateTest
	@$(PHP_TEST) bin/phpunit --filter=PersonReferenceRulesGateTest
	@$(PHP_TEST) bin/phpunit --filter=PersonReferenceSourceGateTest
	@$(PHP_TEST) bin/phpunit --filter=PersonReferenceSourceRulesGateTest

## —— Document custody log mutation gate ———————————————————————————————————————

# Fails CI when `api/src` issues any statement that changes or removes a row of `document_custody` other than
# the one sanctioned: the actor anonymisation a person's erasure runs (docs/adr/documents-custody-log.md D3).
# The log is append-only, and "append-only" had no gate behind it. The engine reads SQL text, DBAL's
# table-level update()/delete(), DQL and the ORM query builder naming the entity class, and remove() in a file
# that names the entity; the sanctioned set is a constant of the gate's own test, so widening it is a diff a
# reviewer reads. It sees neither a migration, nor runtime-built SQL, nor a database-side writer: no role
# separation, GRANT or trigger exists in the tree, and adding one is a separate decision.
#
# Three classes, each selected BY NAME in its own run, for the reason spelled out at the sibling targets: a
# common prefix goes green on a strict subset, so a deleted class would leave the others matching and the
# target reporting success with part of the boundary gone. `failOnEmptyTestSuite` turns a vanished class into
# exit 1. The three are the assertions over the real tree, the falsifiability of the engine per write surface,
# and the pinned blind spots.
php.lint.document-custody: ## Document custody log append-only gate
	@$(PHP_TEST) bin/phpunit --filter=DocumentCustodyMutationGateTest
	@$(PHP_TEST) bin/phpunit --filter=DocumentCustodyMutationRulesGateTest
	@$(PHP_TEST) bin/phpunit --filter=DocumentCustodyMutationBlindSpotGateTest

## —— Replay-erasure callers gate ————————————————————————————————————————————

# Fails CI when a class other than the restore command and the completion sweep's handler takes `ReplayErasure` in its
# constructor: that service erases a document with no operator, no voter and no ledger write, so the set that can hold
# it is the set of ways to erase one unrecorded. The holders of `ApplyErasure` (whose public `apply()` does the same) are held
# to `EraseDocument` and `ReplayErasure`, and the HTTP use case is pinned to a signature with no way to skip the ledger. Constructor injection only; the blind spots are the test's header.
php.lint.replay-erasure: ## ReplayErasure is reachable only from the restore command and the completion handler
	@$(PHP_TEST) bin/phpunit --filter=ReplayErasureCallersGateTest

## —— Crypto read-boundary gate ——————————————————————————————————————————————

# Fails CI when a file under `api/src` outside `Shared/Crypto/` calls a READ method of EnvelopeEncryptor or
# StreamEnvelopeEncryptor (every public method that is not encrypt, seal or destroyScope, derived by reflection so
# a method a port grows tomorrow is a read by default) without being registered beside a test (a PHPUnit
# functional test or a Behat feature) that holds `dek-destroyed` and `decryption-failed`, and a line of
# docs/api-error-contract.md that cites it and names `dek-destroyed` (#418). Both exceptions carry no marker
# and map to 500, which is right on the write path and wrong on a read path, where the first is an expected
# post-erasure outcome; the read boundary translates, and neither shared exception gains a marker.
#
# A green proves the files calling a read method are exactly the registered ones; it does not prove the
# registered test proves anything, nor that the status is the right one, nor a call the tokens do not show
# (the header of the test enumerates them). The registry is empty while no read route exists.
#
# Two classes, each selected BY NAME in its own run, for the reason spelled out at the sibling targets: the
# assertions over the real tree, and the falsifiability of the rules against planted input (which is the only
# thing exercising the registration checks while the registry is empty). A vanished class is an empty suite,
# which `failOnEmptyTestSuite` turns into exit 1.
php.lint.crypto-read-boundary: ## Encryption-port read-caller registration gate (#418)
	@$(PHP_TEST) bin/phpunit --filter=CryptoReadBoundaryGateTest
	@$(PHP_TEST) bin/phpunit --filter=CryptoReadBoundaryRulesGateTest

## —— Documents ingest gate —————————————————————————————————————————————————

# Eight classes, each selected BY NAME in its own run (a common prefix goes green on a strict subset):
#  - DocumentsTransportBoundaryGateTest: ADR invariant 6 over src/Documents — no HTTP transport type and no
#    caller-supplied location past Infrastructure; the sealed filename value is the one exclusion. Asserts its own
#    universe and falsifies its engine on planted sources.
#  - DocumentsNotAuditedGateTest: Document, UploadIntent and DocumentCustody stay out of #[AuditedEntity], and
#    the audit metadata vocabulary names no filename.
#  - DocumentsIngestProofGateTest: production may open `documents.ingest_enabled` — any value but the literal
#    false counts as opening it — only with a valid restore-proof record for the backup mechanism it declares
#    (docs/runbooks/documents-restore-proof.md); the switch may be declared only in config/packages/documents.yaml,
#    the value is also read from a prod container compiled from this source for the run, and DocumentsIngestGate
#    must read exactly that parameter.
#  - DocumentsReadProofGateTest: the same rule for `documents.read_enabled`, with the stricter proof the read route
#    owes — a valid `restore` record AND a valid `drill` record (which carries `ledger_replay_verified`), both for
#    the declared mechanism — over the tracked file and the compiled prod container, and the read controller must
#    read exactly that parameter.
#  - DocumentsSchedulerStorageGateTest: every service that runs the Documents sweeps resolves and mounts the same
#    document storage as php.
#  - DocumentScannerLimitsGateTest: api/clamav/clamd.conf keeps StreamMaxLength, MaxFileSize and MaxScanSize at or
#    above UploadLimits::MAX_ORIGINAL_BYTES with AlertExceedsMax on and MaxScanTime under the scan lease, and the
#    scanner service keeps plaintext off persistent layers (tmpfs temp directory, memswap_limit = mem_limit, core
#    dumps off, digest-pinned image); prod always starts it, dev gates it behind the `scanner` profile.
#  - DocumentRendererGateTest: renderer/render_server.py keeps the bounds PreviewPolicy repeats, reads no environment
#    and starts no shell; the image is FROM a digest-pinned base and runs unprivileged; the merged `renderer` service
#    holds no environment, secret or volume, drops every capability, has a read-only root, a tmpfs work directory
#    sized for what the server holds at once, memswap_limit = mem_limit and core dumps off, and joins ONE internal
#    network that only php joins beside it (dev, prod and rehearsal stacks); prod always starts it, dev gates it
#    behind the `renderer` profile. DocumentRendererConfinementGateTest falsifies the engine that reads the server's
#    confinement (rlimits, undumpable, kill on every way out, renderer taken after the commit) from its code.
#  - UploadRoutePathAgreementGateTest: the content route's path from api/.route-manifest.json is matched by the
#    API whole-query rule, its PWA mirror and both Caddyfile upload matchers, and a near miss by none of them.
#  - UploadSpoolConfinementGateTest: upload_tmp_dir in 10-app.ini is a tmpfs in compose.yaml, prod's swap limit
#    equals its memory limit, and the entrypoint refuses to start over a spool that is not a tmpfs.
# All but the first two read root files through the read-only `./` bind mount at /app/repo, and FAIL without it.
php.lint.documents-ingest: ## Documents ingest gates (boundary, not audited, proof, storage, scanner limits, renderer, route path, spool, pace of a slow transfer)
	@$(PHP_TEST) bin/phpunit --filter=DocumentsTransportBoundaryGateTest
	@$(PHP_TEST) bin/phpunit --filter=DocumentsNotAuditedGateTest
	@$(PHP_TEST) bin/phpunit --filter=DocumentsIngestProofGateTest
	@$(PHP_TEST) bin/phpunit --filter=DocumentsReadProofGateTest
	@$(PHP_TEST) bin/phpunit --filter=DocumentsSchedulerStorageGateTest
	@$(PHP_TEST) bin/phpunit --filter=DocumentScannerLimitsGateTest
	@$(PHP_TEST) bin/phpunit --filter=DocumentRendererGateTest
	@$(PHP_TEST) bin/phpunit --filter=DocumentRendererConfinementGateTest
	@$(PHP_TEST) bin/phpunit --filter=UploadRoutePathAgreementGateTest
	@$(PHP_TEST) bin/phpunit --filter=UploadSpoolConfinementGateTest
	@$(PHP_TEST) bin/phpunit --filter=SlowTransferDeadlineGateTest

## —— Schedule-consumption gate —————————————————————————————————————————————

# Fails CI when an #[AsSchedule] in api/src has no `messenger:consume` command naming its derived
# `scheduler_<name>` transport in compose.yaml AND compose.prod.yaml, or when such a command names a
# scheduler transport no schedule produces. Symfony's AddScheduleMessengerPass creates the transport from
# the attribute alone and messenger.yaml never declares it, so a schedule whose transport nobody consumes
# compiles, registers and ships DEAD with every other gate green — the failure mode that makes "this control
# is scheduled" unfalsifiable. The stale direction is not cosmetic either: Messenger cannot resolve an
# unknown receiver, so a leftover argument fails the worker's next boot instead of degrading.
#
# It reads the ROOT compose files, which the ./api build context does not contain — they arrive through the
# read-only `./` bind mount at /app/repo declared in compose.dev.yaml (the same mechanism the error-contract
# gate uses for docs/). With the mount gone the gate FAILS rather than skipping; a check that quietly does
# nothing reports the same green as a real pass.
#
# Four classes, each selected BY NAME in its own run, for the reason spelled out at the sibling targets: a
# common prefix goes green on a strict subset, so a deleted class would leave the others matching and the
# target reporting success with part of the boundary gone. Each filter's selection is verified with
# `--list-tests`, never assumed — and adding a class to the boundary means adding its run HERE, or its
# falsification silently leaves the gate while every local run still reports green.
#
# The four cover the three rule halves plus the tree: what the sweep sees declared in PHP
# (ScheduleDeclarationRulesGateTest), what it reads as consumed in the compose files
# (ScheduleConsumptionRulesGateTest), how many replicas those files give the consuming service
# (ScheduleReplicaRulesGateTest), and the real tree pairing all of it (ScheduleConsumptionGateTest).
#
# A green proves a transport NAME appears in a consume command and that no root compose file gives its
# consumer more than one replica. It does not prove the worker runs, that the service is deployed, that
# --time-limit is sane, or that any tick ever reached a log — nor that the DEPLOY runs one clock:
# `docker compose up -d --scale svc=2` was measured to leave TWO CONTAINERS RUNNING for a service declaring
# `deploy.replicas: 1`, so the pin binds the repository, not the host.
php.lint.schedule-consumption: ## Schedule transport-consumption gate
	@$(PHP_TEST) bin/phpunit --filter=ScheduleConsumptionGateTest
	@$(PHP_TEST) bin/phpunit --filter=ScheduleConsumptionRulesGateTest
	@$(PHP_TEST) bin/phpunit --filter=ScheduleReplicaRulesGateTest
	@$(PHP_TEST) bin/phpunit --filter=ScheduleStackMergeRulesGateTest
	@$(PHP_TEST) bin/phpunit --filter=ScheduleDeclarationRulesGateTest

## —— Production volume backup gate ————————————————————————————————————————————

# Every volume the production stack declares is archived by backup-prod.sh AND put back by restore-prod.sh, or
# carries a reason why not (ProdVolumeBackupGateTest); and the two scripts do to the image store what they say,
# run over real files with a fake docker (BackupProdImagesGateTest, RestoreProdImagesGateTest,
# RestoreProdRecoveryModeGateTest), and the restore says who it lets back in, or that it cannot (RestoreProdComparisonGateTest,
# RestoreProdLiveStateGateTest), and leaves the application closed over them until somebody opens it (RestoreProdHoldGateTest,
# OpenProdGateTest). Neither the restore nor a deployment leaves the application or its workers stopped when nobody
# reads its output any more (LostTerminalGateTest).
# That the restore command loads a dump older than the live schema, and that the statement which reads who may enter
# answers over both, is RestoreOverNewerSchemaGateTest's, which php.lint.tenancy runs. A green proves neither a real dump, nor the
# offsite copy, nor that the reason given for a volume is a good one.
php.lint.volume-backup: ## Production volumes are backed up and restored, or say why not
	@$(PHP_TEST) bin/phpunit --filter=ProdVolumeBackupGateTest
	@$(PHP_TEST) bin/phpunit --filter=BackupProdImagesGateTest
	@$(PHP_TEST) bin/phpunit --filter=RestoreProdImagesGateTest
	@$(PHP_TEST) bin/phpunit --filter=RestoreProdRecoveryModeGateTest
	@$(PHP_TEST) bin/phpunit --filter=RestoreProdComparisonGateTest
	@$(PHP_TEST) bin/phpunit --filter=RestoreProdLiveStateGateTest
	@$(PHP_TEST) bin/phpunit --filter=RestoreProdHoldGateTest
	@$(PHP_TEST) bin/phpunit --filter=OpenProdGateTest
	@$(PHP_TEST) bin/phpunit --filter=LostTerminalGateTest

## —— Prod-container compile gate ———————————————————————————————————————————

# Compiles the service container in the prod environment and fails if it cannot be built.
#
# It exists because a class can declare itself out of production and nothing checks that the
# declaration is true. `WebDebugToolbarLoaderController` autowires `Twig\Environment`, and TwigBundle
# is registered only under dev/test — so the class is correct only for as long as its
# `#[When(env: 'dev')]` / `#[When(env: 'test')]` attributes survive. Strip them and the prod container
# stops compiling ("Cannot autowire ... references class Twig\Environment but no such service exists"),
# while PHPStan, deptrac, PHPUnit, Behat, composer.check.all and the whole of CI stay green: the only
# thing that reads the prod container is `composer run-script post-install-cmd` inside the
# `frankenphp_prod` image build. `image-scan.yml` builds it weekly and on pull requests that touch its
# Dockerfile, locks or runtime config, but not on one that changes only source, and outside `CI Status`.
# For those the first reader would be the deploy.
#
# A green proves the prod container COMPILES against the vendor tree that is installed here, which is
# the dev one. It does NOT prove the prod image builds: `composer install --no-dev` prunes require-dev,
# so a src class importing a require-dev package still compiles under this gate and dies in the image.
# That direction belongs to composer.check.missing-deps, which is why the two are wired in together.
# It also proves nothing about runtime — only that every service definition can be resolved.
#
# Not strictly read-only, unlike its neighbours in php.quality.dry-run: it rewrites var/cache/prod.
# Three other members of the sweep boot a prod kernel over that directory — php.lint.route-manifest,
# php.lint.openapi and php.lint.persistent-transport — and each declares this target as a prerequisite,
# so make orders them rather than letting the -j4 fan-out race a clear against a boot. Everything else in the sweep runs under APP_ENV=test, and
# PHPStan owns var/cache/phpstan.
#
# The directory is removed rather than cleared through the console: `cache:clear` boots the kernel first, a non-debug
# kernel boots from the container already compiled there, and one compiled before a constructor changed dies on
# ArgumentCountError without clearing anything, so the gate would red on a correct tree until someone deleted it. The guard is there
# because under ENV=prod that directory is the one a live container serves from.
php.lint.prod-container: ## Prod service-container compile gate
	$(call guard_var_writable,php.lint.prod-container)
	@$(PHP_PROD) rm -rf var/cache/prod
	@$(PHP_PROD) php bin/console cache:warmup --env=prod

## —— Route-manifest freshness gate —————————————————————————————————————————

# Fails CI when api/.route-manifest.json is not byte-identical to what the PRODUCTION router
# declares right now. The manifest is the API's committed inventory of its own public paths, and a
# committed inventory nothing re-derives is a document that ages into a lie — the same defect one
# layer up as the client-side path registry it exists to make checkable, whose own docblock has
# said "keep this file in lock-step with routes.yaml and the controller attributes" while nothing
# read it.
#
# The comparison is a plain diff against a fresh dump, so this gate has no rule engine and needs no
# falsification suite: mutate the file, mutate a `#[Route]`, delete a line — each is one diff hunk.
# Like php.lint.openapi and php.lint.config-reference, it is a php.lint.* member that is not a
# PHPUnit `--filter`, because its subject is the LIVE router rather than a repository artifact
# read as data; there is nothing here for api/.artifact-gate-placement to classify.
#
# It is also the enforcement of "do not hand-edit this file". JSON carries no comment, so that
# instruction cannot live in the manifest; it lives in the failure message below, which names the
# generator rather than describing the drift and leaving the reader to guess the remedy.
#
# php.lint.prod-container is a prerequisite for the reason sf.routes.manifest declares it: that
# gate rewrites var/cache/prod, this one boots a prod kernel that reads it, and CI fans
# php.quality.dry-run out with -j4. Sequencing them is what keeps the pair parallel-safe — the
# sweep's "every prerequisite here is read-only" note is about src/, not about var/cache/prod.
#
# WHAT A GREEN PROVES: the committed manifest equals what the router declares, in this checkout,
# against the DEV vendor tree (the limitation php.lint.prod-container records for itself). It does
# not prove a listed path is reachable, authorised, forwarded by Caddy, or wired to a working
# controller; it does not prove an unlisted path is unreachable; and it reconciles nothing against
# any client's copy of these paths, which is the consumer's gate rather than this one.
# The rest of the blind spots are enumerated in api/tools/route-manifest/dump.sh.
#
# The braces around the dump are load-bearing for the same reason they are in sf.routes.manifest:
# `! cd … && docker …` parses as `(! cd …) && docker …`, which short-circuits on a successful `cd`
# and never runs the dump — leaving an empty temp file that diffs against everything.
php.lint.route-manifest: php.lint.prod-container ## Route-manifest freshness gate (committed manifest vs the prod router)
	@actual="$$(mktemp)"; \
	if ! { $(ROUTE_MANIFEST_DUMP) > "$$actual"; }; then \
		rm -f "$$actual"; \
		echo "✗ php.lint.route-manifest: could not read the production router — the check did not run" >&2; \
		exit 1; \
	fi; \
	if diff -u "$(ROUTE_MANIFEST)" "$$actual"; then \
		rm -f "$$actual"; \
		echo "✓ php.lint.route-manifest: api/.route-manifest.json matches the production router"; \
	else \
		rm -f "$$actual"; \
		echo "✗ php.lint.route-manifest: api/.route-manifest.json does not match the production router." >&2; \
		echo "  The file is GENERATED — never hand-edit it. Run 'make sf.routes.manifest' and commit the result." >&2; \
		echo "  Above, '-' is what the committed manifest claims and '+' is what the router declares." >&2; \
		exit 1; \
	fi

## —— API-contract freshness gate ———————————————————————————————————————————

# Fails when api/openapi.json is not byte-identical to what the routes and the DTOs state right
# now. The document is what the PWA's transport types are generated from, so a stale one is a
# client compiling against an API that no longer exists: rename a resource property, add a
# route, change a payload constraint — each is a diff hunk here.
#
# A plain diff against a fresh dump, like php.lint.route-manifest, and for the same reason it
# declares php.lint.prod-container. The generator itself can refuse to produce a document — an
# action whose response it cannot derive and nobody registered, a registry line gone stale, two
# DTOs sharing a short name — and that refusal is this gate's other red.
#
# WHAT A GREEN PROVES: the committed document equals what this checkout derives. Not that the
# derivation is right (the OpenApi* tests hold that), not that the PWA regenerated its types
# from it (`make pwa.contract.dry-run`), and nothing the dump's own header lists:
# api/tools/openapi/dump.sh.
php.lint.openapi: php.lint.prod-container ## API-contract freshness gate (committed openapi.json vs the routes and DTOs)
	@actual="$$(mktemp)"; \
	if ! { $(OPENAPI_DUMP) > "$$actual"; }; then \
		rm -f "$$actual"; \
		echo "✗ php.lint.openapi: the contract could not be derived — read the message above" >&2; \
		exit 1; \
	fi; \
	if diff -u "$(OPENAPI_DOCUMENT)" "$$actual"; then \
		rm -f "$$actual"; \
		echo "✓ php.lint.openapi: api/openapi.json matches the routes and the DTOs"; \
	else \
		rm -f "$$actual"; \
		echo "✗ php.lint.openapi: api/openapi.json does not match what the code states." >&2; \
		echo "  The file is GENERATED — never hand-edit it. Run 'make sf.openapi', then 'make pwa.contract', and commit both." >&2; \
		echo "  Above, '-' is what the committed document claims and '+' is what the code states." >&2; \
		exit 1; \
	fi

## —— Config-reference freshness gate ———————————————————————————————————————

# Fails when `api/config/reference.php` differs from what this vendor tree generates.
#
# The file goes stale in the direction nobody watches. FrameworkBundle's
# `PhpConfigReferenceDumpPass` rewrites it on every DEBUG container compile — `dev` and `test` alike
# — from whatever `vendor/` that checkout holds, so a branch whose vendor tree is OLDER than `main`'s
# rewrites it BACKWARDS the moment someone boots it, and the regression rides along in a pull request
# about something else. Measured with the diff rather than a grep: #926, the twelve-bump batch, is
# the commit that got it RIGHT (`login_throttling.lock_factory` and `remember_me.secure` moved to
# `"auto"` alongside the `symfony/security-bundle` bump that caused them); #924, a PWA-only pull
# request, reverted both, and `69320e5e` moved Mercure's `Default: null` marker from `public_url` to
# `url`. None of those three commit messages mentions the file.
#
# **It compares the COMMITTED BLOB, never the working-tree file, and that is the whole gate.** The
# pass rewrites the tracked file on every debug compile, and this sweep is full of targets that cause
# one: `php.lint.doctrine` alone runs `bin/console` under `APP_ENV=test`. Measured on a planted drift
# — the gate alone exits 2 and names the missing line; `make php.lint.doctrine` then exits 0, says
# nothing, and leaves the file REPAIRED; the gate run after it exits 0 over the identical drift. So
# reading the working tree made this unable to fail, and not as a race it sometimes lost: the gate
# waits on `php.md` and `php.cs.dry-run`, the two heaviest targets in the sweep, while the sibling is
# one console command — under `-j4` the sibling always wins. That is how the monolog-bundle 4.1.0
# bump (#968) shipped a stale reference with every check green.
#
# A green proves the COMMITTED file equals what this checkout generates. What it does not prove, why
# the dump clears `var/cache/dev` rather than deleting the tracked file, and the rest of the blind
# spots: api/tools/config-reference/dump.sh.
php.lint.config-reference: php.md php.cs.dry-run ## Config-reference freshness gate (committed reference.php vs this vendor tree)
	@actual="$$(mktemp)"; \
	if ! { $(CONFIG_REFERENCE_DUMP) > "$$actual"; }; then \
		rm -f "$$actual"; \
		if [ ! -f "$(CONFIG_REFERENCE)" ]; then \
			echo "✗ php.lint.config-reference: $(CONFIG_REFERENCE) was left deleted — recover with 'git checkout -- api/config/reference.php'" >&2; \
		else \
			echo "✗ php.lint.config-reference: could not regenerate the reference — the check did not run" >&2; \
		fi; \
		exit 1; \
	fi; \
	committed="$$(mktemp)"; \
	if ! git -C "$(PROJECT_ROOT)" show "HEAD:$(CONFIG_REFERENCE_PATH)" > "$$committed" 2>/dev/null; then \
		rm -f "$$actual" "$$committed"; \
		echo "✗ php.lint.config-reference: could not read HEAD:$(CONFIG_REFERENCE_PATH) — the check did not run" >&2; \
		exit 1; \
	fi; \
	diff -u "$$committed" "$$actual"; rc=$$?; \
	rm -f "$$actual" "$$committed"; \
	if [ $$rc -eq 0 ]; then \
		echo "✓ php.lint.config-reference: the committed api/config/reference.php matches this vendor tree"; \
	elif [ $$rc -eq 1 ]; then \
		echo "✗ php.lint.config-reference: the COMMITTED api/config/reference.php is stale for the locked dependencies." >&2; \
		echo "  The file is GENERATED — never hand-edit it. Run 'make sf.config.reference' and commit the result." >&2; \
		echo "  Above, '-' is what HEAD holds and '+' is what this vendor tree generates." >&2; \
		echo "  Read HEAD and not the working tree on purpose: a debug compile in this same sweep repairs the file in place, and comparing the repair is what let #968 ship a stale reference green." >&2; \
		exit 1; \
	else \
		echo "✗ php.lint.config-reference: diff could not compare the two files (exit $$rc) — the check did not run" >&2; \
		exit 1; \
	fi

## —— Behat step-vocabulary gate ————————————————————————————————————————————

# Fails CI when the Behat step vocabulary drifts from api/.behat-step-vocabulary: a declared pattern
# classified nowhere, a classification whose pattern is gone, a `used` pattern no scenario reaches, an
# `idle` one a scenario now reaches, a scenario calling a `manual` escape hatch or a `refused` phrasing,
# or a step written in a feature that resolves to no pattern at all.
#
# It exists because the rule it mechanises ("the vocabulary is an asset to spend, never delete a step for
# being unused, search before writing a near-duplicate") lived only in api/CLAUDE.md prose, and prose
# drifts with every gate green: that paragraph counted 205 patterns against 209, 47 features against 49,
# and named a context as wholly idle that thirteen scenarios were reaching, eighteen times.
#
# A green proves each pattern's CLASSIFICATION matches what the features do. It does not prove the
# assertion behind a reached pattern can fail, it does not detect two patterns that say the same thing
# in different words, and its placeholder token is wider than Behat's — the one direction where it
# fails open, and where --strict rather than this gate catches the undispatchable step. The registry
# header enumerates the rest of the blind spots.
php.lint.step-vocabulary: ## Behat step-vocabulary classification gate
	@$(PHP_TEST) bin/phpunit --filter=BehatStepVocabularyGateTest

## —— project-context.md version gate ———————————————————————————————————————

# Fails CI when docs/project-context.md and the manifests it describes disagree, in either direction, or
# when the page claims a version api/.project-context-versions does not bind at all.
#
# That page is not the lightly-read note its history suggests: 60 of the 90 installed skills declare it in
# `persistent_facts`, so it is loaded as foundational context at the start of an agent session rather than
# consulted on demand. A stale line is a false premise handed to the agent before it reads any code,
# asserted with exactly the confidence of a true one.
#
# The versions are gated because they are the part a cheap check can falsify. Measured over that page's
# history, fourteen second-column version numbers have been corrected — twelve of them in one commit
# (#746), immediately before this gate existed. Its normative prose drifted alongside them and remains
# ungated, so a green here is silent about that half; the registry header enumerates the rest of the
# blind spots, including versions glued to their subject by `:` rather than whitespace.
#
# Four classes — the assertions over the real tree, plus falsifiability of the rules for each subject the
# gate reads (the manifest, the page, the registry) — each selected by exact name in its own run, so a
# vanished one is an empty suite rather than a green subset.
php.lint.project-context: ## docs/project-context.md version-claim gate
	@$(PHP_TEST) bin/phpunit --filter=ProjectContextVersionGateTest
	@$(PHP_TEST) bin/phpunit --filter=ProjectContextManifestRulesGateTest
	@$(PHP_TEST) bin/phpunit --filter=ProjectContextPageRulesGateTest
	@$(PHP_TEST) bin/phpunit --filter=ProjectContextRegistryRulesGateTest

## —— Public-access exemption gate ——————————————————————————————————————————

# Fails CI when an `access_control` rule that admits an unauthenticated caller carries no line in
# api/.public-access-exemptions, when a classified rule no longer admits one, when a classification
# disagrees with what it matches, when a prefix exemption is not bounded by the file it names, or when the
# terminal default-deny rule is gone or no longer last.
#
# The firewall is the entire authorization story for a caller with no session, and until this gate nothing
# read its allowlist: PermissionCatalogCoversEveryGatedRouteTest covers permissions in the catalog, which
# says nothing about routes gated by nothing at all. Adding an exemption was a one-line diff no build read.
#
# Three shapes admit an anonymous caller and only one says so, which is why the universe is derived from a
# rule's EFFECT rather than from the PUBLIC_ACCESS token: `route:` is an alternative matcher Symfony accepts
# alongside `path:`, and a rule whose `roles` are absent or empty is stronger still — AccessListener returns
# before deciding anything, so the route is open and the token never appears. Both were measured passing a
# token-keyed sweep, one of them with an anonymous 200 out of the database probe. A rule whose admission the
# gate cannot evaluate (`allow_if`, `request_matcher`) is refused rather than assumed safe.
#
# The invariant is one-target-vs-subtree, not the anchor character. Demanding `$` everywhere would go red on
# `^/api/test/`, a deliberate prefix — and a gate that reds on a correct line ends its life as a suppression.
# But the anchor alone proves nothing either: `^/api/v1/(a|b)$` and `^/api/v1/health.*$` are both anchored
# and both span a set, the second reopening the exact subtree whose loss of anchoring made the database
# probe anonymous. So `exact` means a literal path between the anchors, and a `prefix` must name the FILE
# that keeps its subtree out of production — which this gate then opens, because "inert in prod" otherwise
# has the shape of a #[When(env: 'dev')] guard: correct until an unrelated edit moves it, every other gate
# green, first read by the deploy.
#
# The routing sweep covers what Symfony imports — `{routes}/*` and `{routes}/{env}/*`, YAML and PHP alike.
# A narrower one was measured leaving a `/api/test/` route live in the prod router with this gate green.
# PHP routing is code, so it gets a TEXTUAL confinement heuristic rather than a parser: a red says the
# exemption's confinement cannot be ESTABLISHED, never that a route is reachable, and its green says no such
# file names the prefix — not that none registers a route under it.
#
# Two classes — the assertions over the real tree, and falsifiability of the rules against synthetic input —
# each selected by exact name in its own run, so a vanished one is an empty suite rather than a green
# subset. A green proves every exemption is listed, formed, bounded and consumed; it never judges whether
# the exemption should exist, and the registry header enumerates the rest of the blind spots.
php.lint.public-access: ## Firewall public-exemption classification gate
	@$(PHP_TEST) bin/phpunit --filter=PublicAccessExemptionGateTest
	@$(PHP_TEST) bin/phpunit --filter=PublicAccessExemptionRulesGateTest

## —— Credential-proof gate ———————————————————————————————————————————————

# Fails CI when a route in api/.route-manifest.json has no line in api/.credential-proof-policy, when a line
# names a route the router no longer declares, when an `anonymous` route is not one the firewall exempts, or
# when a `credential-affecting` route's action does not spend CurrentPasswordProofThrottle and call
# PasswordHasher::verify() BEFORE invoking a use-case method that calls ProveCurrentPassword::ensure().
# Creating, replacing or destroying the caller's own credential re-proves the current password against the one
# per-identity budget — a rule that lived in a docblock until a third route shipped without it. A `code-proof`
# route (an act proven by the second factor) must spend a SecondFactorProofBudget of its own BEFORE invoking a
# use-case method that verifies the proof, and meets the password rules too when it re-proves the password. Five
# classes — the tree, the registry-side rules, the password proof over an action, the code proof over an action,
# and the token reader deciding what a call is — each selected by name in its own run so a vanished one is an
# empty suite rather than a green subset; the registry header enumerates the blind spots.
php.lint.credential-proof: ## Credential-affecting route current-password proof gate
	@$(PHP_TEST) bin/phpunit --filter=CredentialProofGateTest
	@$(PHP_TEST) bin/phpunit --filter=CredentialProofRulesGateTest
	@$(PHP_TEST) bin/phpunit --filter=CredentialProofActionRulesGateTest
	@$(PHP_TEST) bin/phpunit --filter=CodeProofRulesGateTest
	@$(PHP_TEST) bin/phpunit --filter=PhpCallSitesTest

# The one lint member that uses the DATABASE: the table universe is asked of the migrated `<dbname>_test`, since
# Doctrine's metadata knows nothing of the raw-DBAL tables. Hence the prerequisite, which is idempotent. It has to
# stay the only one: a gate here truncates that database, and the sweep runs its members at once, so one that dumps
# it from another target deadlocks. That is why RestoreOverNewerSchemaGateTest runs here, in its turn.
php.lint.tenancy: db.test.prepare ## Tenancy gates: tables, queries, routes, entry points and who may create or choose an organization
	@$(PHP_TEST) bin/phpunit --filter=TenancyTablePolicyGateTest
	@$(PHP_TEST) bin/phpunit --filter=TenancyPolicyShapeGateTest
	@$(PHP_TEST) bin/phpunit --filter=TenancyTableRulesGateTest
	@$(PHP_TEST) bin/phpunit --filter=RowSecurityEfficacyGateTest
	@$(PHP_TEST) bin/phpunit --filter=RowSecurityEstimateGateTest
	@$(PHP_TEST) bin/phpunit --filter=RowSecurityResetGateTest
	@$(PHP_TEST) bin/phpunit --filter=TenantStampPropagationFunctionalTest
	@$(PHP_TEST) bin/phpunit --filter=DatabaseRoleHoldersGateTest
	@$(PHP_TEST) bin/phpunit --filter=SweepConnectionHoldersGateTest
	@$(PHP_TEST) bin/phpunit --filter=TenantSharedStateGateTest
	@$(PHP_TEST) bin/phpunit --filter=SharedStateRulesGateTest
	@$(PHP_TEST) bin/phpunit --filter=DumpedContainerGateTest
	@$(PHP_TEST) bin/phpunit --filter=TenancyRegistryGrammarGateTest
	@$(PHP_TEST) bin/phpunit --filter=DatabaseRoleBootGateTest
	@$(PHP_TEST) bin/phpunit --filter=TenantEntryPointGateTest
	@$(PHP_TEST) bin/phpunit --filter=TenantEntryPointRulesGateTest
	@$(PHP_TEST) bin/phpunit --filter=TenantContextOwnershipGateTest
	@$(PHP_TEST) bin/phpunit --filter=ProjectedPersonEventGateTest
	@$(PHP_TEST) bin/phpunit --filter=RealtimeOwnershipGateTest
	@$(PHP_TEST) bin/phpunit --filter=RealtimeIsolationAtTheHubTest
	@$(PHP_TEST) bin/phpunit --filter=TenantIsolationPolicyGateTest
	@$(PHP_TEST) bin/phpunit --filter=TenantIsolationPolicyRulesGateTest
	@$(PHP_TEST) bin/phpunit --filter=TenantIsolationUniverseGateTest
	@$(PHP_TEST) bin/phpunit --filter=SecondOrganizationGateTest
	@$(PHP_TEST) bin/phpunit --filter=TenantPredicateGateTest
	@$(PHP_TEST) bin/phpunit --filter=TenantBypassAllowlistGateTest
	@$(PHP_TEST) bin/phpunit --filter=TenantPredicateRulesGateTest
	@$(PHP_TEST) bin/phpunit --filter=TenantPredicateConditionRulesGateTest
	@$(PHP_TEST) bin/phpunit --filter=TenantPredicateBlindSpotGateTest
	@$(PHP_TEST) bin/phpunit --filter=RestoreOverNewerSchemaGateTest

## —— Artifact-gate placement gate ——————————————————————————————————————————

# Fails CI when an artifact gate — a kernel-free test whose subject is a repository artifact rather than a
# running behaviour — carries no line in api/.artifact-gate-placement, when a line names a file the sweep no
# longer finds, when the placement a line declares is not the placement the file's own path has, or when a
# file is added to api/tests/Unit/Gate/Support/, the one directory still holding rule engines
# outside api/tests/Support/ and a set that may only shrink.
#
# It exists because the convention was load-bearing and unwritten. Every GATE target above selects its
# classes by `--filter` on class name; all but one select out of api/tests/Unit/Gate/, whose
# name is HISTORICAL — it names the folder's founding member and never tracked what landed on it. With no
# rule stating which case a new gate is in, placement was settled by whichever neighbour got copied, and one
# subject ended up in the home, mirrored on a module, and in a second one-file
# tests/Functional/Gate/. docs/rules/testing.md states the rule; this gate is what keeps it
# from being another paragraph.
#
# Three classes, each selected BY NAME in its own run, for the reason spelled out at the sibling targets: a
# common prefix goes green on a strict subset, so a deleted class would leave the others matching and the
# target reporting success with part of the boundary gone. Each filter's selection is verified with
# `--list-tests`, never assumed.
#
# A green proves every artifact gate the sweep SEES is classified and sits where its line says. Outside the
# home that sweep is a text heuristic erring in both directions — it skips a gate that also credits
# production coverage (sixteen such tests today, all already mirrored on their module) and admits any test
# importing a rule engine — and a gate it never matched has no line to go stale, which is how one sat
# unclassified through this gate's first green run. It never judges a classification. The registry header
# enumerates the rest, and says why the list cannot be exhaustive.
php.lint.skills-sync: ## BMad skill-sync guardrail gate (runs the script over throwaway checkouts)
	@$(PHP_TEST) bin/phpunit --filter=BmadSkillsSyncGuardrailGateTest

php.lint.gate-placement: ## Artifact-gate placement classification gate
	@$(PHP_TEST) bin/phpunit --filter=ArtifactGatePlacementGateTest
	@$(PHP_TEST) bin/phpunit --filter=ArtifactGatePlacementRulesGateTest
	@$(PHP_TEST) bin/phpunit --filter=ArtifactGateDetectionRulesGateTest

# CI runs PHPUnit suite by suite, so the suites of phpunit.dist.xml, the matrices of ci.yml and the reports in
# sonar-project.properties must name the same tests, each once. Its own target because the gate cannot be trusted to a
# shard: the one it would have to miss is the one that holds it.
php.lint.phpunit-shards: ## PHPUnit shard partition gate (every test file in exactly one suite, every suite in every CI matrix and in Sonar)
	@$(PHP_TEST) bin/phpunit --filter=PhpunitShardPartitionGateTest

## —— Buffered-log sink: what reaches it, and how long it is kept ———————————

# Two targets, two axes, and neither substitutes for the other. `php://stderr` under Docker's json-file
# driver is where Monolog's prod handler flushes its buffer, and until these landed the sink had no owner
# on either axis: nothing bounded how long a record was kept, and nothing bounded what a record could be.
#
# CONTENT. `console` and `messenger` sit inside the prod `fingers_crossed` handler (it excludes only
# `deprecation` and `observability`) and both have producers logging ABOVE `action_level: error`, so their
# records do not merely buffer — they flush the preceding fifty. The console error listener writes a
# failing process's full argv under `command`, and two commands here take a person's email while one takes
# a password in clear. ConsoleCommandRedactionProcessor reduces that value to the command NAME; this gate
# pins that the listener still writes the carrier and that the processor is still enrolled logger-wide,
# neither of which any assertion over a fabricated record can prove. The amplification half pins the set of
# levels each installed producer on those two channels activates at, so a framework bump that adds an
# activating record — or puts a message PAYLOAD back into one — goes red instead of silently widening what
# the sink holds.
# The enrolment gate reads the DUMPED production container, and compiles its own from this source for the run: a prod
# kernel never revalidates a cached one, so a cache from an earlier configuration would answer for this one.
php.lint.log-carriers: ## Buffered-log carrier gate (console argv redaction + channel amplification + messenger payload pin + redaction enrolment)
	@$(PHP_TEST) bin/phpunit --filter=ConsoleCommandCarrierGateTest
	@$(PHP_TEST) bin/phpunit --filter=BufferedChannelAmplificationGateTest
	@$(PHP_TEST) bin/phpunit --filter=MessengerRecordPayloadGateTest
	@$(PHP_TEST) bin/phpunit --filter=PersonDataRedactionEnrolmentGateTest

# RETENTION. No compose file declared a `logging:` block, so every container ran the json-file driver's
# unbounded default and any record that reached it outlived the `audit_log` prune, the
# `messenger_messages` prune and the GDPR erasure use cases — all of which have owners. Each service now
# declares a bounded block, and this reads the root compose files (compose.rehearsal.yaml included) the way Compose merges them: a
# service an overlay merely extends inherits the base block, a service an overlay INTRODUCES has no base
# and must spell its own. It refuses an interpolated bound for the same reason the schedule gate refuses an
# interpolated replica count — a bound an env file can widen is not a bound — and pins the service set so
# a file that stopped declaring services cannot pass by having nothing to check.
#
# What a green proves is the DECLARATION. It says nothing about the host daemon, nothing about a container
# started outside these files, and it does not make the sink erasable: rotation evicts by VOLUME, so an
# idle deployment keeps its oldest line indefinitely. There is still no TTL and no erasure path, recorded
# as a residual in PRODUCTION_SECURITY_CHECKLIST.md §7 rather than implied closed by this target existing.
php.lint.log-retention: ## Bounded container-log retention gate (compose `logging:` blocks) and the production APP_DEBUG pin
	@$(PHP_TEST) bin/phpunit --filter=BoundedContainerLogRetentionGateTest
	@$(PHP_TEST) bin/phpunit --filter=ProdDebugPinGateTest

## —— Accepted-risk tag (structural half only — issue #863) ——————————————————

# An "accept, don't fix" disposition recorded only in prose (a docblock, a spec paragraph) has no open,
# searchable tracking record -- the acceptance is invisible to audit. This is the offline half only: it
# validates that every `@accepted-risk #<issue>` tag under api/src, the implementation-artifact specs and
# docs/adr is well-formed and co-located with real rationale (a content floor, never a semantic "disposition sentence"
# lookup -- this gate cannot know which sentence that is). Whether the referenced issue is still OPEN is a
# separate, independent GitHub Actions job (.github/workflows/accepted-risk-live-state.yml) with network
# access -- deliberately not merged into this target, which stays zero-network like every other php.lint.*.
#
# Two classes, each selected by name: AcceptedRiskTagRulesGateTest falsifies the grammar/paragraph/floor
# rules against fixtures before AcceptedRiskTagGateTest trusts them on the real tree.
php.lint.accepted-risk: ## Accepted-risk tag structural gate (grammar + paragraph co-location; see #863)
	@$(PHP_TEST) bin/phpunit --filter=AcceptedRiskTagRulesGateTest
	@$(PHP_TEST) bin/phpunit --filter=AcceptedRiskTagGateTest

# PHP binds only the LAST doc comment before a declaration, so an earlier one is inert while still reading
# as documentation -- and a `@return` on it is a false type statement PHPStan reads straight past. Nothing
# else in the toolchain sees it: php-cs-fixer's `phpdoc_to_comment` is the rule for this shape, it is off
# here, and turning it on wants 48 files rewritten while catching none of the live instances (measured).
php.lint.stacked-docblock: ## Superseded-docblock gate (a doc comment PHP binds past)
	@$(PHP_TEST) bin/phpunit --filter=StackedDocblockRulesGateTest
	@$(PHP_TEST) bin/phpunit --filter=StackedDocblockGateTest

## —— Deptrac (architectural boundaries) ————————————————————————————————————

# Static, AST-aware gate over api/src enforcing three concerns in one ruleset
# (tools/deptrac/deptrac.yaml): hexagonal layering (Infrastructure -> Application
# -> Domain), bounded-context isolation (defence-in-depth alongside the
# auto-discovering php.lint.bounded-context), and the Domain/Application external-
# dependency allowlist (issue #301 / ADR external-dependencies-in-domain). Analyse
# is read-only, so it is safe in the parallel php.quality.dry-run fan-out. The cache
# lives under var/cache so it never litters the api root.
#
# --fail-on-uncovered: a dependency whose target matches no layer (a vendor not in
# the allowlist) fails the gate instead of passing as a silent "uncovered" count.
# Every framework an inner/Infrastructure layer touches must be modelled as a
# Vendor.* layer and explicitly permitted — so adding a new third-party dependency
# is a conscious, reviewable change, not an invisible leak.
DEPTRAC = vendor/bin/deptrac --config-file=tools/deptrac/deptrac.yaml --cache-file=var/cache/.deptrac.cache --no-progress

php.deptrac: ## Deptrac architecture gate (layering + bounded-context + dep allowlist); pass c= for extra args
	@$(PHP_TEST) $(DEPTRAC) analyse --fail-on-uncovered $(c)

# Regenerates the grandfathered inner-layer dependency baseline. The wrapper script
# strips the published cross-context seams that deptrac's baseline formatter re-dumps
# (they stay single-sourced in skip_violations in deptrac.yaml) and re-prepends the
# header — see tools/deptrac/regen-baseline.sh.
php.deptrac.baseline: ## Regenerate the deptrac baseline (grandfathered inner-layer deps; seams stripped)
	@$(PHP_TEST) sh tools/deptrac/regen-baseline.sh

## —— Aggregates ——————————————————————————————————————————————————————————

# `php.cs.dry-run` is appended LAST (after every mutating fixer) on purpose:
# `php.cs` runs phpcbf in apply mode with an `exit ≤2` tolerance, and phpcbf has
# NO fixer for the line-length sniff — so an over-120/over-160 line is silently
# masked here and only fails later in CI's `php.quality.dry-run`. Re-running the
# strict, read-only `php.cs.dry-run` at the end makes `make php.quality` FAIL on
# that drift locally, so it is caught before commit/push instead of on CI. History: long-line drift slipped through on the keyset PR.
php.quality: php.stan php.rector php.cs-fixer php.md php.cs php.gherkin php.lint.yaml php.lint.doctrine php.lint.error-contract php.lint.bounded-context php.lint.event-bus php.lint.orm-sort-direction php.lint.translation-coverage php.lint.audit-resource php.lint.audit-evidence php.lint.persistent-transport php.lint.person-reference php.lint.document-custody php.lint.replay-erasure php.lint.crypto-read-boundary php.lint.documents-ingest php.lint.schedule-consumption php.lint.volume-backup php.lint.step-vocabulary php.lint.project-context php.lint.public-access php.lint.credential-proof php.lint.tenancy php.lint.gate-placement php.lint.phpunit-shards php.lint.skills-sync php.lint.log-carriers php.lint.log-retention php.lint.accepted-risk php.lint.stacked-docblock php.lint.composer-stability php.lint.prod-container php.lint.route-manifest php.lint.openapi php.lint.config-reference composer.check.missing-deps php.deptrac php.cs.dry-run ## Full PHP lint sweep

# Check-only sweep for CI / pre-push: the read-only subset of php.quality that is
# currently green, fanned out in parallel. Two wins over php.quality:
#   1. Gating — php.quality runs the fixers in APPLY mode (rector process,
#      cs-fixer fix, phpcbf), so in an ephemeral CI container it
#      auto-fixes drift and exits 0; these check variants FAIL on drift instead.
#   2. Parallel-safe — every prerequisite here is read-only with respect to the working tree, so
#      CI can fan them out with `make -j --output-sync=target` without racing. The one member that
#      can write is `php.lint.config-reference`, and only on a run that is about to fail: it clears
#      `var/cache/dev` to force the recompile rather than deleting the tracked file, so the pass
#      rewrites `api/config/reference.php` only when it is genuinely stale. It is sequenced after
#      `php.md` and `php.cs.dry-run` — the two members whose input sets reach `api/config/` — and the
#      file is excluded in `api/tools/phpmd/phpmd.xml` as well, because a prerequisite list is an
#      enumeration and the exclusion is a mechanism.
# Every php.* target execs into the running php container, which CI already has up from
# `docker.up.wait.no-build.api`; php.lint.yaml and php.lint.doctrine boot the kernel there and the
# error-contract gate reads docs/ through that service's read-only bind mount.
#
# phpcs IS gated here via php.cs.dry-run: its line-length backlog was cleaned up
# (all lines ≤120), so plain `phpcs` now FAILS on any new >120 (warning) / >160
# (error) line instead of being masked by phpcbf's `exit ≤2` tolerance.
#
# PHPStan `level: max` is the sole type-checking gate — there is no second
# analyser to reconcile it with.
php.quality.dry-run: php.stan php.rector.dry-run php.cs-fixer.dry-run php.md php.cs.dry-run php.gherkin php.lint.yaml php.lint.doctrine php.lint.error-contract php.lint.bounded-context php.lint.event-bus php.lint.orm-sort-direction php.lint.translation-coverage php.lint.audit-resource php.lint.audit-evidence php.lint.persistent-transport php.lint.person-reference php.lint.document-custody php.lint.replay-erasure php.lint.crypto-read-boundary php.lint.documents-ingest php.lint.schedule-consumption php.lint.volume-backup php.lint.step-vocabulary php.lint.project-context php.lint.public-access php.lint.credential-proof php.lint.tenancy php.lint.gate-placement php.lint.phpunit-shards php.lint.skills-sync php.lint.log-carriers php.lint.log-retention php.lint.accepted-risk php.lint.stacked-docblock php.lint.composer-stability php.lint.prod-container php.lint.route-manifest php.lint.openapi php.lint.config-reference composer.check.missing-deps php.deptrac ## Check-only PHP lint sweep (CI; read-only, parallel-safe)

# The one command to run before pushing PHP: apply the fixers, then prove the tree is clean the way CI reads it,
# then run the suite. Each step answers something the others cannot:
#   1. php.quality — leaves the tree FORMATTED (rector, cs-fixer and phpcbf rewrite files in place). Its exit 0
#      is not evidence of cleanliness, because a fixer that repaired the drift exits 0 over it.
#   2. php.quality.dry-run — the check-only sweep CI runs, on the tree step 1 left. Skipping it is what reddened
#      #1228: a green php.quality and a red php.cs-fixer.dry-run.
#   3. php.unit — the gates no php.lint.* target selects by class name, which therefore run only in the suite
#      (MessengerSendBoundaryGateTest and MailAssemblyBoundaryGateTest are two): a green sweep says nothing
#      about them, and CI reads them in the API Tests jobs.
# Sub-makes, not prerequisites: prerequisites are ordered only when make runs serial, and a caller's -j would
# race the in-place fixers of step 1 against the checks of step 2. Every step is pinned -j1. CI fans step 2 out
# with -j4, but that changes how long it takes and not what it checks, and on a many-core host the overlap of
# rector, PHPStan and cs-fixer (each parallel per core) exceeds the php container's memory cap and kills members
# with 137.
# A 137 in step 1 is the other cause: the dev stack watches api/src, so a fixer that rewrites a file there
# restarts the php container under the exec that is running. The tree is formatted by then, so the recipe says
# so and a second run goes through; retrying in the recipe would also repeat a genuine failure unannounced.
# Not covered: Behat (php.behat, minutes more, CI runs it) and anything outside PHP. Fixers may have rewritten
# files, so stage what `git status --short` lists before committing.
php.prepush: ## Before pushing PHP: php.quality (apply) → php.quality.dry-run (CI's check) → php.unit
	@$(MAKE) --no-print-directory -j1 php.quality || { \
		echo "php.prepush: php.quality failed. If the error was 137, a fixer rewrote a file under api/src and the dev watcher restarted php: wait for it to be healthy and run php.prepush again."; \
		exit 1; }
	@$(MAKE) --no-print-directory -j1 php.quality.dry-run
	@$(MAKE) --no-print-directory -j1 php.unit
	@echo "php.prepush: green. The fixers ran in apply mode - stage any file 'git status --short' lists before committing."

.PHONY: php.stan php.stan.baseline \
        php.rector php.rector.dry-run \
        php.cs-fixer php.cs-fixer.dry-run \
        php.md php.cs php.cs.dry-run \
        php.gherkin php.gherkin.rules \
        php.lint.doctrine php.lint.yaml \
        php.lint.error-contract php.lint.bounded-context php.lint.event-bus php.lint.orm-sort-direction php.lint.translation-coverage php.lint.audit-resource php.lint.audit-evidence \
        php.lint.persistent-transport php.lint.person-reference php.lint.document-custody php.lint.replay-erasure php.lint.crypto-read-boundary php.lint.documents-ingest php.lint.schedule-consumption php.lint.volume-backup php.lint.step-vocabulary \
        php.lint.composer-stability php.lint.prod-container php.lint.route-manifest php.lint.openapi php.lint.config-reference php.lint.project-context php.lint.public-access php.lint.credential-proof php.lint.tenancy \
        php.lint.gate-placement php.lint.phpunit-shards php.lint.skills-sync php.lint.log-carriers php.lint.log-retention \
        php.lint.accepted-risk php.lint.stacked-docblock \
        php.deptrac php.deptrac.baseline \
        php.quality php.quality.dry-run
