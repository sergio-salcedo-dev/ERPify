# =============================================================================
# Supply chain — secret scan and vulnerability scan of the production images
# =============================================================================

# Both scanners run from the digests pinned in tools/supply-chain/compose.yaml. Exceptions: .gitleaks.toml and
# .trivyignore.yaml, one entry each with its reason.
SUPPLY_CHAIN := docker compose -p supply-chain -f tools/supply-chain/compose.yaml run --rm -T

# --redact because a finding is printed in a public CI log; the two ignore flags leave .gitleaks.toml as the only
# place an exception can be written.
GITLEAKS_FLAGS := --config=/scan-config.toml --redact=100 --verbose --no-banner --no-color \
	--ignore-gitleaks-allow --gitleaks-ignore-path=/dev/null

# The commits a branch adds. The commits rather than the net diff: a secret committed and then removed is still
# published by the push.
SECRETS_RANGE ?= origin/main..HEAD

# What a deploy builds, resolved from the overlay it uses. The template env file only satisfies compose's required
# variables; its values are placeholders. `php` is also the image of both workers.
SCAN_IMAGES_PREFIX := supply-chain-scan-
SCAN_COMPOSE := IMAGES_PREFIX=$(SCAN_IMAGES_PREFIX) docker compose -p supply-chain \
	--env-file .env.prod.example -f compose.yaml -f compose.prod.yaml
# php | pwa — the services whose production image is scanned.
SCAN_SERVICES ?= php pwa

## —— Supply chain ——

# Tracked files only, streamed into the container: a local .env or a vendor tree is never read. A stream that arrives
# empty or cut short fails the unpacking rather than being scanned as a clean tree.
secrets.scan: ## Scan every tracked file for committed secrets (gitleaks, docker)
	@cd $(PROJECT_ROOT) && git ls-files -z | tar --null --files-from=- --create | \
		$(SUPPLY_CHAIN) -v "$(PROJECT_ROOT)/.gitleaks.toml:/scan-config.toml:ro" --entrypoint sh gitleaks -euc \
		'mkdir /tmp/scan; cd /tmp/scan; tar -xf -; test -f CLAUDE.md; exec gitleaks dir . "$$@"' \
		sh $(GITLEAKS_FLAGS) $(c)

# The range is resolved here first, so that one git cannot read stops the target rather than reaching the scanner.
# Merge commits are not part of a `git log -p`: what a conflict resolution introduces is read by `secrets.scan` on main.
# The common git dir is mounted at its own path because a linked worktree's `.git` is a file pointing to it.
secrets.scan.diff: ## Scan the commits a branch adds for secrets; scope with `SECRETS_RANGE=origin/main..HEAD`
	@cd $(PROJECT_ROOT) && count="$$(git rev-list --count --no-merges $(SECRETS_RANGE))" && \
	echo "→ $$count commit(s) in $(SECRETS_RANGE)" && \
	common="$$(git rev-parse --path-format=absolute --git-common-dir)" && \
	$(SUPPLY_CHAIN) -v "$$common:$$common:ro" -v "$(PROJECT_ROOT):$(PROJECT_ROOT):ro" \
		-v "$(PROJECT_ROOT)/.gitleaks.toml:/scan-config.toml:ro" \
		gitleaks git $(PROJECT_ROOT) --log-opts='$(SECRETS_RANGE)' $(GITLEAKS_FLAGS) $(c)

# --no-cache: a cached apt layer would be scanned at the age of the cache, not as the next deploy would build it.
images.build.scan: ## Build the production images the way a deploy does, under a tag of their own; scope with `SCAN_SERVICES=php`
	@cd $(PROJECT_ROOT) && $(SCAN_COMPOSE) build --pull --no-cache $(SCAN_SERVICES)

# The scanner reads a saved tar, which is what spares it the docker socket. Every image is scanned before the verdict.
images.scan: ## Fail on a fixable HIGH/CRITICAL vulnerability in the images of `images.build.scan` (trivy, docker + network)
	@cd $(PROJECT_ROOT) && rc=0; for service in $(SCAN_SERVICES); do \
		image="$(SCAN_IMAGES_PREFIX)app-$$service-prod"; \
		echo "→ $$image"; \
		docker save "$$image" | \
			$(SUPPLY_CHAIN) -v "$(PROJECT_ROOT)/.trivyignore.yaml:/trivyignore.yaml:ro" --entrypoint sh trivy -euc \
			'cat > /tmp/image.tar; exec trivy image --input /tmp/image.tar "$$@"' sh \
			--scanners vuln --severity HIGH,CRITICAL --ignore-unfixed --ignorefile /trivyignore.yaml \
			--show-suppressed --exit-code 1 --no-progress $(c) || rc=1; \
	done; exit "$$rc"

.PHONY: secrets.scan secrets.scan.diff images.build.scan images.scan
