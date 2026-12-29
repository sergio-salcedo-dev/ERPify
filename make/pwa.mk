# =============================================================================
# PWA - Next.js install/dev/build/test/lint (host execution only).
# =============================================================================

# All targets run on the host via $(pwa_cmd) (defined in config.mk), not in
# the pwa container — see make/CONVENTIONS.md §7.1 and §8 for the rationale.
#
# Target names match CI (.github/workflows/ci.yml):
#   pwa.install / pwa.update / pwa.upgrade / pwa.dev
#   pwa.production.build / pwa.production.start
#   pwa.quality.dry-run / pwa.quality
#   pwa.contract / pwa.contract.dry-run
#   pwa.lint[.dry-run] / pwa.lint.graph / pwa.format[.dry-run]
#   pwa.test / pwa.test.unit[.watch] / pwa.test.e2e[.reports]
#   pwa.clean.soft / pwa.clean.all (destructive)

.PHONY: pwa.install pwa.install.if-missing pwa.update pwa.upgrade pwa.dev \
        pwa.production.build pwa.production.start \
        pwa.quality.dry-run pwa.quality pwa.contract pwa.contract.dry-run \
        pwa.lint.dry-run pwa.lint pwa.lint.graph pwa.format.dry-run pwa.format pwa.typecheck \
        pwa.test pwa.test.unit pwa.test.unit.coverage pwa.test.unit.watch pwa.test.e2e pwa.test.e2e.reports npm.dev.e2e \
        pwa.util.extract.testids pwa.chown.next pwa.clean.soft pwa.clean.all pwa.clean.sudo

## —— PWA install / dev / build ——

pwa.install: ## Install dependencies in the PWA directory (auto-cleans empty root-owned node_modules left by the dev compose volume)
	@if [ -d $(PWA_ROOT)/node_modules ] && [ ! -w $(PWA_ROOT)/node_modules ] && [ -z "$$(ls -A $(PWA_ROOT)/node_modules 2>/dev/null)" ]; then \
		echo "Removing empty root-owned pwa/node_modules (Docker mount artifact)…"; \
		$(DOCKER_COMPOSE) stop $(PWA_SERVICE) 2>/dev/null || true; \
		docker run --rm -v "$(PWA_ROOT):/work" -w /work alpine rmdir node_modules || true; \
	fi
	@$(call pwa_cmd,npm ci)

pwa.install.if-missing: ## Run pwa.install only if pwa/node_modules is missing or unhealthy
	@if [ -d $(PWA_ROOT)/node_modules ] && [ -w $(PWA_ROOT)/node_modules ] && [ -n "$$(ls -A $(PWA_ROOT)/node_modules 2>/dev/null)" ]; then \
		: ; \
	else \
		$(MAKE) --no-print-directory pwa.install; \
	fi

pwa.update: ## Safe update dependencies (within semantic version ranges)
	@$(call pwa_cmd,npm update)

pwa.upgrade: ## Force upgrade all dependencies to the latest versions (npm-check-updates). Uses --legacy-peer-deps because cross-major bumps routinely trip npm's strict peer resolver on transitive ranges (a config package pinning its plugin at an exact version is the usual shape).
	@$(call pwa_cmd,npx npm-check-updates -u && npm install --legacy-peer-deps)

pwa.dev: ## Next dev server (Turbopack) on host :80 (needs pwa/.env.local)
	@$(call pwa_cmd,npm run dev)


## —— PWA production ——

pwa.production.build: ## Next production build
	@$(call pwa_cmd,npm run build)

pwa.production.start: ## Start production server on port 80
	@$(call pwa_cmd,npm run start)

## —— PWA quality ——

pwa.quality.dry-run: pwa.contract.dry-run pwa.lint.dry-run pwa.lint.graph pwa.format.dry-run pwa.typecheck ## Full PWA lint (API contract + ESLint + dependency-cruiser + Prettier + Typecheck)

pwa.quality: pwa.contract.dry-run pwa.lint pwa.lint.graph pwa.format pwa.typecheck ## Full PWA lint (API contract + ESLint + dependency-cruiser + Prettier + Typecheck)

## —— PWA API contract ——

# The transport types the adapters compile against, generated from api/openapi.json — which is
# itself generated from the API's code by `make sf.openapi`. The check is a prerequisite of BOTH
# quality targets and never the writer: a stale file is a reason to stop, and rewriting it inside
# a lint run would turn a red into a silently different typecheck. It needs no container and no
# node_modules beyond Node itself.
pwa.contract: ## Regenerate the PWA's API transport types from api/openapi.json
	@$(call pwa_cmd,npm run --silent contract:generate)

pwa.contract.dry-run: ## API-contract freshness gate (committed PWA types vs api/openapi.json)
	@$(call pwa_cmd,npm run --silent contract:check)

## —— PWA lint (ESLint) ——

pwa.lint.dry-run: pwa.install.if-missing ## ESLint (check only); pass c='…' for extra args
	@$(call pwa_cmd,npm run lint -- $(c))

pwa.lint: pwa.install.if-missing ## ESLint --fix
	@$(call pwa_cmd,npm run lint:fix)

## —— PWA graph boundaries (dependency-cruiser) ——

# Check-only by nature, so one target serves both pwa.quality and .dry-run.
# Sibling of ESLint's no-restricted-imports, not a replacement — see the role
# split in pwa/.dependency-cruiser.cjs.
pwa.lint.graph: pwa.install.if-missing ## dependency-cruiser boundary gate over pwa/src; pass c='…' for extra args
	@$(call pwa_cmd,npm run lint:graph -- $(c))

## —— PWA format (Prettier) ——

pwa.format.dry-run: pwa.install.if-missing ## Prettier check (no writes)
	@$(call pwa_cmd,npm run format)

pwa.format: pwa.install.if-missing ## Prettier --write
	@$(call pwa_cmd,npm run format:fix)

## —— PWA typecheck (tsc) ——

pwa.typecheck: pwa.install.if-missing ## Typecheck PWA (tsc --noEmit)
	@$(call pwa_cmd,npm run typecheck -- --incremental false)

## —— Unit Tests (Vitest) ——

pwa.test.unit: pwa.install.if-missing ## Run unit tests with Vitest (run once); pass c='…' for extra args (e.g. c='path/to/file.test.ts')
	@$(call pwa_cmd,npm run test:unit -- $(c))

pwa.test.unit.coverage: pwa.install.if-missing ## Vitest with coverage → pwa/coverage/lcov.info (SonarCloud import)
	@$(call pwa_cmd,npm run test:unit -- --coverage $(c))
	@# Vitest writes SF: paths relative to pwa/; rewrite to repo-root-relative
	@# (pwa/src/…) so SonarCloud's projectBaseDir resolves them against pwa/src.
	@sed -i 's#^SF:src/#SF:pwa/src/#' $(PWA_ROOT)/coverage/lcov.info

pwa.test.unit.watch: pwa.install.if-missing ## Run unit tests (Vitest) watch mode
	@$(call pwa_cmd,npm run test:watch)

## —— E2E Tests (Playwright) ——

# E2E fixture user — seeded into the running stack before the Playwright run so the `setup` project can log in
# against the default-deny /api (there is no login UI yet). The org is provisioned first, then the user is
# created as the installation administrator (ADMIN identity + organization membership) via the CLI bootstrap
# path — there is no generic user-create command. Idempotent: a second provision / duplicate email just fails
# the CLI, swallowed.
# Keep the values in sync with E2E_USER_* in pwa/tests/e2e/constants.ts.
E2E_USER_EMAIL ?= e2e@erpify.test
E2E_USER_PASSWORD ?= e2ePassword123
E2E_ORG_NAME ?= E2E-Test-Organization

# Suspend/deactivate needs an ACTIVE NON-admin target the admin can transition — the admin itself is the only
# ADMIN, so suspending it hits the last-active-admin guard (409). There is no create-active-user CLI (only
# invite→INVITED and admin-create), so this login-less e2e fixture is seeded via raw SQL, exactly as the Behat
# and functional suites seed identity rows. It NEVER authenticates (only the admin logs in and transitions it),
# so `password_hash` is deliberately NULL. What a spec does to it, a suspension or the MANAGER role the
# re-grant spec leaves, is on its membership, so both rows are upserted: the smoke starts from an ACTIVE VIEWER on
# every run. `json_build_array` builds the roles JSON
# without embedded double quotes, so the SQL carries through the make→console layers with no escaping.
E2E_SUSPENDABLE_EMAIL ?= e2e-suspendable@erpify.test
E2E_SUSPENDABLE_ID ?= 0190e2e5-5050-7050-8050-000000000001

# Recovery-redemption fixture user — the identity `recovery-redeemed-notice-real-api.spec.ts` redeems a recovery
# secret as. Never the shared admin above: a redemption signs out every OTHER session of the account, which would
# revoke the per-worker sessions `authenticatedTest` mints for that admin under every sibling spec. Seeded through
# the same CLI bootstrap as the admin (password hashed by the configured hasher, ADMIN identity + membership in one
# transaction) because it must sign in with a password, which neither SQL nor an invitation can give it without a
# precomputed hash or reading a mail. Idempotent the same way: a duplicate email fails the CLI, swallowed.
# Keep the values in sync with E2E_RECOVERY_USER_* in pwa/tests/e2e/constants.ts.
E2E_RECOVERY_EMAIL ?= e2e-recovery@erpify.test
E2E_RECOVERY_PASSWORD ?= e2eRecoveryPassword123

# Avatar fixture user — the identity `users-avatar-real-api.spec.ts` signs in as, on a session of its own, to set
# and clear its own avatar. Never the shared admin above: the PHP probe `UserAvatarThroughCaddyTest` writes that
# identity's avatar on the same stack and `make -j` runs both lanes at once. Seeded and made idempotent exactly like
# the recovery user (an ADMIN is needed to read the register the spec asserts against).
# Keep the values in sync with E2E_AVATAR_USER_* in pwa/tests/e2e/constants.ts.
E2E_AVATAR_EMAIL ?= e2e-avatar@erpify.test
E2E_AVATAR_PASSWORD ?= e2eAvatarPassword123

# Second-factor fixture user — the identity `second-factor-real-api.spec.ts` enrols, signs in with a code and a
# recovery code, and disables. Never the shared admin above: with a factor on, the per-worker password-only session
# mint would be refused, and confirming the factor ends every other session of the account. Seeded and made
# idempotent like the recovery user; the spec resets a factor a failed run left behind before it starts.
# Keep the values in sync with E2E_TOTP_USER_* in pwa/tests/e2e/constants.ts.
E2E_TOTP_EMAIL ?= e2e-totp@erpify.test
E2E_TOTP_PASSWORD ?= e2eTotpPassword123

# Language fixture user — the identity `language-real-api.spec.ts` stores a language for. Never the shared admin above:
# a stored language decides the language of every page that identity opens, so the sibling specs would run in it, and
# nothing in the API puts it back to "never chosen". Seeded and made idempotent like the recovery user.
# Keep the values in sync with E2E_LANGUAGE_USER_* in pwa/tests/e2e/constants.ts.
E2E_LANGUAGE_EMAIL ?= e2e-language@erpify.test
E2E_LANGUAGE_PASSWORD ?= e2eLanguagePassword123

# An administrator reaches only the people of their organization, so the seeded member needs a membership too. The check
# divides by the number of memberships, because an insert that selected nobody succeeds.
E2E_SUSPENDABLE_IDENTITY_SQL = INSERT INTO identity_user (id, email, password_hash, status, failed_attempts, created_at, updated_at) VALUES ('$(E2E_SUSPENDABLE_ID)', '$(E2E_SUSPENDABLE_EMAIL)', NULL, 'ACTIVE', 0, NOW(), NOW()) ON CONFLICT (email) DO UPDATE SET status = 'ACTIVE', updated_at = NOW()
E2E_SUSPENDABLE_MEMBERSHIP_SQL = INSERT INTO membership (id, user_id, organization_id, roles, status, created_at, updated_at) SELECT gen_random_uuid(), id, (SELECT id FROM organization WHERE id <> '$(E2E_SECOND_ORG_ID)'), json_build_array('VIEWER'), 'ACTIVE', NOW(), NOW() FROM identity_user WHERE email = '$(E2E_SUSPENDABLE_EMAIL)' ON CONFLICT (user_id, organization_id) DO UPDATE SET roles = EXCLUDED.roles, status = EXCLUDED.status, updated_at = NOW()
E2E_SUSPENDABLE_CHECK_SQL = SELECT 1 / COUNT(*) AS seeded FROM membership m JOIN identity_user u ON u.id = m.user_id WHERE u.email = '$(E2E_SUSPENDABLE_EMAIL)'

# One statement on the connection no row-level security policy holds, because the application's own writes no membership
# with nobody in context. Each may be repeated, so a failure is a real one: it stops the run and shows what was said.
# Somebody may belong to several organizations and the CLI provisions one, so the second is seeded by SQL, after every
# account the CLI creates: it creates an administrator only while there is one organization to put them in.
# $(E2E_TWO_ORGS_EMAIL) is an ADMIN of the first and a VIEWER of the second, and a retired session in the first says where
# they worked last, so a sign-in asks them nothing. $(E2E_CHOOSER_EMAIL) is an ADMIN of both and left no session, so
# their first sign-in of a run is asked where to work; a later one is not. Keep the values in sync with
# E2E_TWO_ORGS_* and E2E_CHOOSER_* in pwa/tests/e2e/constants.ts.
E2E_SECOND_ORG_ID ?= 0190e2e5-5050-7050-8050-000000000002
E2E_SECOND_ORG_NAME ?= E2E-Second-Organization
E2E_TWO_ORGS_EMAIL ?= e2e-two-orgs@erpify.test
E2E_TWO_ORGS_PASSWORD ?= e2eTwoOrgsPassword123
E2E_CHOOSER_EMAIL ?= e2e-chooser@erpify.test
E2E_CHOOSER_PASSWORD ?= e2eChooserPassword123
E2E_SECOND_ORG_SQL = INSERT INTO organization (id, name, created_at, updated_at) VALUES ('$(E2E_SECOND_ORG_ID)', '$(E2E_SECOND_ORG_NAME)', NOW(), NOW()) ON CONFLICT (id) DO NOTHING
E2E_SECOND_MEMBERSHIPS_SQL = INSERT INTO membership (id, user_id, organization_id, roles, status, created_at, updated_at) SELECT gen_random_uuid(), id, '$(E2E_SECOND_ORG_ID)', json_build_array(CASE email WHEN '$(E2E_CHOOSER_EMAIL)' THEN 'ADMIN' ELSE 'VIEWER' END), 'ACTIVE', NOW(), NOW() FROM identity_user WHERE email IN ('$(E2E_TWO_ORGS_EMAIL)', '$(E2E_CHOOSER_EMAIL)') ON CONFLICT (user_id, organization_id) DO UPDATE SET roles = EXCLUDED.roles, status = EXCLUDED.status, updated_at = NOW()
E2E_FORGET_SESSIONS_SQL = DELETE FROM iam_session WHERE user_id IN (SELECT id FROM identity_user WHERE email IN ('$(E2E_TWO_ORGS_EMAIL)', '$(E2E_CHOOSER_EMAIL)'))
E2E_LAST_USED_SQL = INSERT INTO iam_session (id, user_id, organization_id, status, expires_at, revoked_at, device, created_at, updated_at) SELECT gen_random_uuid(), user_id, organization_id, 'REVOKED', NOW(), NOW(), 'e2e seed', NOW(), NOW() FROM membership JOIN identity_user u ON u.id = user_id WHERE u.email = '$(E2E_TWO_ORGS_EMAIL)' AND organization_id <> '$(E2E_SECOND_ORG_ID)'
E2E_SECOND_CHECK_SQL = SELECT 1 / (CASE WHEN COUNT(*) = 4 THEN 1 ELSE 0 END) AS seeded FROM membership m JOIN identity_user u ON u.id = m.user_id WHERE u.email IN ('$(E2E_TWO_ORGS_EMAIL)', '$(E2E_CHOOSER_EMAIL)')
define e2e_seed
said=$$($(MAKE) --no-print-directory sf c="dbal:run-sql --connection=sweep \"$(1)\"" 2>&1) || { echo "$$said"; echo "[e2e] the rows above could not be seeded."; exit 1; }
endef

pwa.test.e2e: pwa.install.if-missing ## Run end-to-end tests with Playwright; CI_SHARD=N CI_TOTAL_SHARDS=M for sharded runs; pass c='…' for extra args
	@echo "[e2e] seeding org + admin $(E2E_USER_EMAIL) (idempotent; non-zero is expected when already seeded)…"
	@$(MAKE) --no-print-directory sf c='organization:provision $(E2E_ORG_NAME)' >/dev/null 2>&1 || true
	@$(MAKE) --no-print-directory sf c='organization:administrator:create $(E2E_USER_EMAIL) $(E2E_USER_PASSWORD)' >/dev/null 2>&1 \
		&& echo "[e2e] org + admin seeded." \
		|| echo "[e2e] seed non-zero: fine if already seeded; if login then fails, provision/admin-create genuinely failed (check the stack)."
	@echo "[e2e] seeding recovery-redemption identity $(E2E_RECOVERY_EMAIL) (idempotent; non-zero is expected when already seeded)…"
	@$(MAKE) --no-print-directory sf c='organization:administrator:create $(E2E_RECOVERY_EMAIL) $(E2E_RECOVERY_PASSWORD)' >/dev/null 2>&1 \
		&& echo "[e2e] recovery-redemption identity seeded." \
		|| echo "[e2e] recovery seed non-zero: fine if already seeded; if the recovery-redeemed-notice spec then fails to log in, admin-create genuinely failed (check the stack)."
	@echo "[e2e] seeding avatar identity $(E2E_AVATAR_EMAIL) (idempotent; non-zero is expected when already seeded)…"
	@$(MAKE) --no-print-directory sf c='organization:administrator:create $(E2E_AVATAR_EMAIL) $(E2E_AVATAR_PASSWORD)' >/dev/null 2>&1 \
		&& echo "[e2e] avatar identity seeded." \
		|| echo "[e2e] avatar seed non-zero: fine if already seeded; if the users-avatar spec then fails to log in, admin-create genuinely failed (check the stack)."
	@echo "[e2e] seeding second-factor identity $(E2E_TOTP_EMAIL) (idempotent; non-zero is expected when already seeded)…"
	@$(MAKE) --no-print-directory sf c='organization:administrator:create $(E2E_TOTP_EMAIL) $(E2E_TOTP_PASSWORD)' >/dev/null 2>&1 \
		&& echo "[e2e] second-factor identity seeded." \
		|| echo "[e2e] second-factor seed non-zero: fine if already seeded; if the second-factor spec then fails to log in, admin-create genuinely failed (check the stack)."
	@echo "[e2e] seeding language identity $(E2E_LANGUAGE_EMAIL) (idempotent; non-zero is expected when already seeded)…"
	@$(MAKE) --no-print-directory sf c='organization:administrator:create $(E2E_LANGUAGE_EMAIL) $(E2E_LANGUAGE_PASSWORD)' >/dev/null 2>&1 \
		&& echo "[e2e] language identity seeded." \
		|| echo "[e2e] language seed non-zero: fine if already seeded; if the language-real-api spec then fails to log in, admin-create genuinely failed (check the stack)."
	@echo "[e2e] seeding ACTIVE non-admin $(E2E_SUSPENDABLE_EMAIL) (re-activated each run for the suspend spec)…"
	@$(call e2e_seed,$(E2E_SUSPENDABLE_IDENTITY_SQL))
	@$(call e2e_seed,$(E2E_SUSPENDABLE_MEMBERSHIP_SQL))
	@$(call e2e_seed,$(E2E_SUSPENDABLE_CHECK_SQL))
	@echo "[e2e] suspendable member seeded (ACTIVE, VIEWER, of the organization)."
	@echo "[e2e] seeding two people of two organizations, $(E2E_TWO_ORGS_EMAIL) and $(E2E_CHOOSER_EMAIL)…"
	@$(MAKE) --no-print-directory sf c='organization:administrator:create $(E2E_TWO_ORGS_EMAIL) $(E2E_TWO_ORGS_PASSWORD)' >/dev/null 2>&1 || true
	@$(MAKE) --no-print-directory sf c='organization:administrator:create $(E2E_CHOOSER_EMAIL) $(E2E_CHOOSER_PASSWORD)' >/dev/null 2>&1 || true
	@$(call e2e_seed,$(E2E_SECOND_ORG_SQL))
	@$(call e2e_seed,$(E2E_SECOND_MEMBERSHIPS_SQL))
	@$(call e2e_seed,$(E2E_FORGET_SESSIONS_SQL))
	@$(call e2e_seed,$(E2E_LAST_USED_SQL))
	@$(call e2e_seed,$(E2E_SECOND_CHECK_SQL))
	@echo "[e2e] people of two organizations seeded."
	@if [ -n "$(CI_SHARD)" ] && [ -n "$(CI_TOTAL_SHARDS)" ]; then \
		$(call pwa_cmd,npm run test:e2e:shard -- $(CI_SHARD)/$(CI_TOTAL_SHARDS) $(c)); \
	else \
		$(call pwa_cmd,npm run test:e2e -- $(c)); \
	fi

pwa.test.e2e.reports: ## Open the Playwright test HTML report
	@$(call pwa_cmd,npm run test:e2e:reports)

npm.dev.e2e: ## Start development server for E2E testing on port 3000
	@$(call pwa_cmd,npm run dev:e2e)

## —— PWA tests ——

pwa.test: pwa.test.unit pwa.test.e2e ## Full PWA test suite (Vitest + Playwright)

## —— PWA utilities ——

pwa.util.extract.testids: ## Extract data-testid attributes
	@./scripts/extract-testids.sh pwa/reports/data-testid/testids.txt pwa/src

## —— PWA ownership ——

# The host `pwa.dev` (Turbopack on :80) and `pwa.test.e2e` (its Next webServer)
# regenerate several build artifacts on the host tree: .next/trace, the
# .next-e2e dir, plus the root-level next-env.d.ts and tsconfig.tsbuildinfo. When
# a container/worktree stack wrote any of them as root onto the bind mount, the
# host process fails with EACCES (mkdir .next-e2e/dev, open next-env.d.ts, …).
# This reclaims ownership of every such regenerable artifact for the host user
# WITHOUT deleting the build cache (unlike pwa.clean.sudo). Mirrors sf.chown.var.
# Missing paths are skipped; all listed paths are Next/TS-regenerated, so a chown
# (not a wipe) is always safe.
PWA_CHOWN_TARGETS := .next .next-e2e next-env.d.ts tsconfig.tsbuildinfo
pwa.chown.next: ## Reclaim ownership of root-owned pwa Next/TS build artifacts (.next, .next-e2e, next-env.d.ts, tsconfig.tsbuildinfo); fixes host EACCES (requires sudo; dev/test only)
	$(call guard_var_writable,pwa.chown.next)
	@for d in $(addprefix $(PWA_ROOT)/,$(PWA_CHOWN_TARGETS)); do \
		[ -e "$$d" ] || continue; \
		sudo chown -R $(shell id -u):$(shell id -g) "$$d" \
			|| { echo "✗ chown failed on $$d — sudo could not authenticate (run this from a terminal, not an agent shell)"; exit 1; }; \
	done
	@echo "✓ pwa Next/TS build artifacts now owned by $(shell id -un)"

## —— PWA clean ——

pwa.clean.soft: ## Remove .next, .next-e2e
	@$(call pwa_cmd,npm run clean)

pwa.clean.all: pwa.clean.soft ## Remove node_modules, .next, .next-e2e (destructive)
	@$(call pwa_cmd,rm -rf node_modules)

# Host-side sudo wipe. The dev container now keeps .next / .next-e2e in named
# volumes (pwa_next / pwa_next_e2e), so a fresh stack no longer writes them
# root-owned onto the host tree — wipe those with `docker compose down -v` (or
# remove the volumes). This target stays as an escape hatch for root-owned
# leftovers from pre-volume checkouts (and host node_modules). Mirrors
# pwa.clean.all's target set (node_modules, .next, .next-e2e).
pwa.clean.sudo: ## Wipe pwa node_modules/.next/.next-e2e host-side (requires sudo; dev/test only)
	$(call guard_var_writable,pwa.clean.sudo)
	@sudo rm -rf $(PWA_ROOT)/node_modules $(PWA_ROOT)/.next $(PWA_ROOT)/.next-e2e
