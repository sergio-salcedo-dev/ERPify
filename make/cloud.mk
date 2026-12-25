# =============================================================================
# Cloud agent sessions — one command from a fresh container to truthful gates.
# Runbook: docs/runbooks/cloud-agent-session.md.
# =============================================================================

## —— Cloud agent session ——————————————————————————————————————————————————

cloud.bootstrap: ## Prepare a cloud agent container: docker, PHP image from api/Dockerfile, stack, test database, proofs (pass c='--no-verify' to skip the proofs)
	@bash $(PROJECT_ROOT)/scripts/cloud-session/bootstrap.sh $(c)

# What the script cannot derive without re-implementing config.mk: the image tag this checkout's
# stack expects, and the compose invocation that builds it and stops its php.
cloud.image.name:
	@printf '%s\n' '$(IMAGES_PREFIX)app-php-dev'

cloud.image.build:
	$(DOCKER_COMPOSE) build $(c) php

cloud.php.stop:
	$(DOCKER_COMPOSE) stop php

.PHONY: cloud.bootstrap cloud.image.name cloud.image.build cloud.php.stop
