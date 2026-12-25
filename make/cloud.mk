# =============================================================================
# Cloud agent sessions — one command from a fresh container to truthful gates.
# =============================================================================
#
# A cloud agent container reaches the network through a TLS-re-terminating
# egress gateway and a host-only agent proxy, so the image build and Composer
# inside the containers fail there with the repository's files exactly as they
# ship. scripts/cloud-session/bootstrap.sh supplies what that environment lacks
# through a machine-local compose overlay (see CLOUD_SESSION_OVERLAY in
# config.mk) instead of a second Dockerfile. Measured causes and what still
# cannot run there: docs/runbooks/cloud-agent-session.md.

.PHONY: cloud.bootstrap cloud.image.name cloud.image.build

## —— Cloud agent session ——————————————————————————————————————————————————

cloud.bootstrap: ## Prepare a cloud agent container: docker, PHP image from api/Dockerfile, stack, test database, proofs (pass c='--no-verify' to skip the proofs)
	@bash $(PROJECT_ROOT)/scripts/cloud-session/bootstrap.sh $(c)

# The two facts the script cannot derive without re-implementing config.mk: the image tag this
# checkout's stack expects, and the compose invocation that builds it.
cloud.image.name:
	@printf '%s\n' '$(IMAGES_PREFIX)app-php-dev'

cloud.image.build:
	$(DOCKER_COMPOSE) build php
