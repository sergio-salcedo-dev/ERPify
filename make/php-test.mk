# =============================================================================
# PHP test suites (PHPUnit + Behat).
# =============================================================================

# Target names match CI (.github/workflows/ci.yml):
#   php.unit / php.behat / php.test

.PHONY: php.unit php.unit.coverage \
		php.behat php.behat.coverage \
		php.test \
		php.bench php.scanner.integration php.renderer.integration php.ledger.integration

## —— PHP Unit ——

# PHPUnit runs from the app vendor (bin/phpunit) — no separate tools tree to
# install (api/tools/phpunit holds only bootstrap.php + phpunit.dist.xml).
#
# PHPUNIT_MEMORY_LIMIT (make/config.mk, default 512M): the whole suite runs in
# one process and peaks at 127–145 MB — PHPUnit's own `Memory:` line over a full
# run, which is only observable under an already-raised limit because the run
# dies first otherwise. That figure drifts up as the suite and its dependencies
# grow — a doctrine-bundle minor moved it several MB — so read it as a floor for
# the ceiling, not a fixed number. The peak falls in the functional phase and
# lands on the image's 128M default, so whichever test makes the next allocation
# is the one that dies, a different one each run. Filtered runs stay below it (a
# `--filter` gate peaks ~55 MB), which is why php.bench and the php.lint.* gates
# need no flag. Raised on this invocation only: the image default keeps bounding
# real HTTP requests. 512M is margin over the measured peak, not a measured need.
php.unit: db.test.prepare ## PHPUnit; pass c='…' for extra args (e.g. c='--filter SomeTest')
	@$(PHP_TEST) php -d memory_limit=$(PHPUNIT_MEMORY_LIMIT) bin/phpunit $(c)

# The real-clamd test, opt-in. The default suite binds a fake scanner and never reaches a network one; this starts
# the `scanner` compose profile (a ~1 GiB daemon whose signatures download on a cold start, so the first run takes
# minutes), waits for its healthcheck, and runs the `scanner` group with RUN_SCANNER_INTEGRATION set. It measures what
# only a real clamd can: that exactly MAX_ORIGINAL_BYTES is scanned, one byte more and an archive past MaxFiles or
# MaxRecursion are limit answers, and EICAR is infected. Not a member of any quality sweep or of CI.
php.scanner.integration: ## Real-clamd integration test (opt-in; starts the `scanner` profile, stops it afterwards)
	$(DOCKER_COMPOSE) --profile scanner up --wait --no-build --detach scanner
	@status=0; \
	$(PHP_TEST) env RUN_SCANNER_INTEGRATION=1 php -d memory_limit=512M bin/phpunit --group scanner || status=$$?; \
	$(DOCKER_COMPOSE) --profile scanner stop scanner; \
	exit $$status

# The real-renderer test. The default suite binds a fake renderer and never reaches a network one; this builds
# and starts the `renderer` compose profile (poppler behind renderer/render_server.py), waits for its healthcheck, and
# runs the `renderer` group with RUN_RENDERER_INTEGRATION set. It measures what only the real sidecar can: that a page of
# a real PDF comes back as an image the pipeline takes, that a page past the last one, a damaged file and an abandoned
# exchange each get their own answer, and that the bounds PreviewPolicy repeats are the ones the server enforces. Not a
# member of any quality sweep; CI runs it as a step of the API Tests job.
php.renderer.integration: ## Real page-renderer integration test (builds and starts the `renderer` profile, stops it afterwards)
	$(DOCKER_COMPOSE) --profile renderer up --wait --build --detach renderer
	@status=0; \
	$(PHP_TEST) env RUN_RENDERER_INTEGRATION=1 php -d memory_limit=512M bin/phpunit --group renderer || status=$$?; \
	$(DOCKER_COMPOSE) --profile renderer stop renderer; \
	exit $$status

# The real-restic test, opt-in. The default suite binds a fake ledger and the adapter's unit test runs against a stand-in
# `restic` script; this starts the `ledger` compose profile (an append-only `rest-server` on the compose network), waits for
# its healthcheck, and runs the `ledger` group with RUN_LEDGER_INTEGRATION set. It measures what only a real repository can:
# the write-and-list round trip, that a `restic forget` does not remove an entry, and that a corrupted snapshot file makes
# the ledger unreadable. Needs the php image built with restic (`make docker.build`). Not a member of any quality sweep or of CI.
php.ledger.integration: ## Real restic + append-only rest-server integration test (opt-in; starts the `ledger` profile, stops it afterwards)
	$(DOCKER_COMPOSE) --profile ledger up --wait --no-build --detach ledger
	@status=0; \
	$(PHP_TEST) env RUN_LEDGER_INTEGRATION=1 php -d memory_limit=512M bin/phpunit --group ledger || status=$$?; \
	$(DOCKER_COMPOSE) --profile ledger stop ledger; \
	exit $$status

# Clover report for SonarCloud (sonar.php.coverage.reportPaths). Runs with
# XDEBUG_MODE=coverage (the image ships Xdebug off). PHPUnit writes absolute
# in-container file names (/app/api/src/…); rewrite them to repo-root-relative
# (api/src/…) so SonarCloud's projectBaseDir resolves them in its own checkout.
#
# --do-not-fail-on-phpunit-warning: coverage mode validates every #[CoversClass]
# target against the coverage source scope (src/), so tests covering test-tree
# support utilities raise PHPUnit warnings ("not a valid target for code
# coverage") that the no-coverage `php.unit` gate never sees. This is a
# report-generation target, not the gate — `php.unit` keeps failOnWarning strict.
# Warnings still print, only the exit code is relaxed.
#
# memory_limit=1G: Xdebug coverage instrumentation holds per-line maps for the
# whole run, on top of the suite's own footprint, and exhausts the image's
# default 128M near the end of the suite.
#
# CI runs it once for each test suite of phpunit.dist.xml, side by side, and names each report:
#   make php.unit.coverage c='--testsuite functional' COVERAGE_CLOVER=var/coverage/functional-clover.xml
COVERAGE_CLOVER := var/coverage/clover.xml
php.unit.coverage: db.test.prepare ## PHPUnit with clover coverage → api/var/coverage/clover.xml (Xdebug coverage mode; report only — php.unit is the gate)
	@$(PHP_TEST_COVERAGE) php -d memory_limit=1G bin/phpunit --coverage-clover $(COVERAGE_CLOVER) --do-not-fail-on-phpunit-warning $(c)
	@sed -i 's#name="[^"]*/api/src/#name="api/src/#g' $(API_ROOT)/$(COVERAGE_CLOVER)

## —— Behat ——

# Behat runs from the app vendor, like PHPUnit — no separate tools tree to install.
# The config file is discovered from the cwd (api/behat.dist.php), so no -c is needed.
#
# Strictness is declared in api/behat.dist.php, not here: a control attached to one shell recipe is
# absent from every other way the suite is invoked. BehatSuiteCoverageGateTest pins it there.
php.behat: ## Behat (strict via behat.dist.php: an undefined step fails); pass c='…', example: php.behat c='features/backoffice/bank/get.feature'
	@$(PHP_BEHAT) vendor/bin/behat --format=pretty $(c)

# Clover report of the acceptance lane for SonarCloud, beside php.unit.coverage's. Most controllers and
# Doctrine adapters are exercised only here, so without it they read as 0 % covered however many scenarios
# drive them. The `coverage` profile in api/behat.dist.php adds the collector; XDEBUG_MODE=coverage gives it
# a driver, and `--xdebug` keeps it: Behat otherwise re-executes itself without the extension (composer's
# xdebug-handler), and the collector then reports that no driver is available and writes nothing.
#
# CI runs this target INSTEAD of php.behat, so it is a gate as well as a report: the profile inherits the
# default one whole, strict result interpretation included (an undefined step exits 1 under both).
#
# Paths are rewritten to repo-root-relative for the reason php.unit.coverage gives, and inside the
# container: the collector creates var/coverage/ there as root on a fresh checkout, so a host sed cannot
# write beside it. memory_limit=1G for the reason php.unit.coverage gives.
COVERAGE_BEHAT_CLOVER := var/coverage/behat-clover.xml
php.behat.coverage: ## Behat with clover coverage → api/var/coverage/behat-clover.xml (Xdebug coverage mode; the run CI gates on)
	@$(PHP_BEHAT_COVERAGE) php -d memory_limit=1G vendor/bin/behat --profile=coverage --xdebug --format=progress $(c)
	@$(PHP_CONT) sed -i 's#name="[^"]*/api/src/#name="api/src/#g' $(COVERAGE_BEHAT_CLOVER)

## —— benchmarks ——

php.bench: db.test.prepare ## Run listener performance-budget benchmarks (opt-in, default php.unit skips)
ifeq ($(IN_CONTAINER),false)
	@cd $(API_ROOT) && APP_ENV=test RUN_BENCHMARKS=1 bin/phpunit --group benchmark $(c)
else
	@$(DOCKER_COMPOSE_EXEC) -e APP_ENV=test -e RUN_BENCHMARKS=1 $(PHP_SERVICE) bin/phpunit --group benchmark $(c)
endif


## —— All PHP tests ——

php.test: php.unit php.behat ## Full PHP test suite (PHPUnit + Behat)
