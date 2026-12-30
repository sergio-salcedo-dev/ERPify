# =============================================================================
# Supply chain — secret scan, advisory audit of the lock files, vulnerability scan of the production images
# =============================================================================

# Everything runs from the digests pinned in tools/supply-chain/compose.yaml, through the scripts beside it.
# Exceptions: .gitleaks.toml and .trivyignore.yaml, one entry each with its reason.

# The commits a branch adds. The commits rather than the net diff: a secret committed and then removed is still
# published by the push.
SECRETS_RANGE ?= origin/main..HEAD

# The images a deploy builds, resolved from the overlay it uses. The template env file only satisfies compose's required
# variables; its values are placeholders. `php` is also the image of both workers.
SCAN_IMAGES_PREFIX := supply-chain-scan-
SCAN_COMPOSE := IMAGES_PREFIX=$(SCAN_IMAGES_PREFIX) docker compose -p supply-chain \
	--env-file .env.prod.example -f compose.yaml -f compose.prod.yaml
# php | pwa | renderer — the services whose production image is scanned.
SCAN_SERVICES ?= php pwa renderer
# What `images.scan` reads for each. The PWA's lock file as well, because a package bundled into a Next chunk leaves no
# record in the image. An unknown service has no entry, which fails.
SCAN_TARGETS_php := $(SCAN_IMAGES_PREFIX)app-php-prod
SCAN_TARGETS_pwa := $(SCAN_IMAGES_PREFIX)app-pwa-prod lock:pwa/package-lock.json
SCAN_TARGETS_renderer := $(SCAN_IMAGES_PREFIX)app-renderer
scan_targets = $(foreach service,$(or $(strip $(SCAN_SERVICES)),$(error SCAN_SERVICES is empty: nothing would be scanned)),$(or $(SCAN_TARGETS_$(service)),$(error SCAN_SERVICES: no production image is known for '$(service)')))

# composer | npm — the registry clients whose lock file is audited.
AUDIT_CLIENTS ?= composer npm

## —— Supply chain ——

secrets.scan: ## Scan every tracked file for committed secrets (gitleaks, docker)
	@$(PROJECT_ROOT)/tools/supply-chain/scan-secrets.sh tree

# Merge commits are not part of a `git log -p`: what a conflict resolution introduces is read by `secrets.scan`.
secrets.scan.diff: ## Scan the commits a branch adds for secrets; scope with `SECRETS_RANGE=origin/main..HEAD`
	@$(PROJECT_ROOT)/tools/supply-chain/scan-secrets.sh range '$(SECRETS_RANGE)'

# --pull --no-cache, as `make docker.build` has it: a cached apt layer would be scanned at the age of the cache. The
# verdict therefore holds for a host that builds the same way before `up`; one that reuses its layers may ship older
# packages than the ones scanned.
images.build.scan: ## Build the production images from scratch, under a tag of their own; scope with `SCAN_SERVICES=php`
	@: $(scan_targets)
	@cd $(PROJECT_ROOT) && $(SCAN_COMPOSE) build --pull --no-cache $(SCAN_SERVICES)

images.scan: ## Fail on a fixable HIGH/CRITICAL vulnerability in the images of `images.build.scan` (trivy, docker + network)
	@$(PROJECT_ROOT)/tools/supply-chain/scan-images.sh $(scan_targets)

# Every lock is audited before the verdict. Not in `ci.quality` nor in ci.yml: an advisory published overnight against
# an unchanged lock is not the fault of the pull request it would turn red (.github/workflows/dependency-audit.yml).
# make answers 2 for a finding and for "NO VERDICT" alike, and the text tells them apart; audit-lock.sh itself answers 1
# and 2. DependencyAuditGateTest holds what it concludes from each answer.
deps.audit: ## Check composer.lock and package-lock.json against published advisories (docker + network); scope with `AUDIT_CLIENTS=npm`
	@status=0; for client in $(or $(strip $(AUDIT_CLIENTS)),$(error AUDIT_CLIENTS is empty: nothing would be audited)); do \
		$(PROJECT_ROOT)/tools/supply-chain/audit-lock.sh "$$client" || status=1; \
	done; exit "$$status"

.PHONY: secrets.scan secrets.scan.diff images.build.scan images.scan deps.audit
