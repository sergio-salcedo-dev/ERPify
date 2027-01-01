#syntax=docker/dockerfile:1
#
# Adapted from https://github.com/dunglas/symfony-docker — stage names and healthcheck pattern
# aligned with https://github.com/api-platform/api-platform/blob/main/api/Dockerfile
# (PHP 8.5 + ERPify prod slim stage retained).
#
# The different stages of this Dockerfile are meant to be built into separate images
# https://docs.docker.com/build/building/multi-stage/#stop-at-a-specific-build-stage
# https://docs.docker.com/reference/compose-file/build/#target

# PHP and its web server. The tag beside the digest is what keeps dependabot's docker ecosystem on the PHP 8.5 line: with
# a bare digest it follows `latest`, which moves to the next PHP minor as soon as one is released.
FROM dunglas/frankenphp:1-php8.5@sha256:b4d48156eddb8f24b56b27f19d046745d2b27c7a576f2d762c31d02937361e93 AS frankenphp_upstream

# The erasure ledger's client (docs/adr/documents-custody-log.md D11), built here because the official 0.20.0 binary is
# compiled with Go 1.27.4 and golang.org/x/net 0.62.0, both with known HIGH vulnerabilities and no newer restic release
# to move to.
#
# Nothing uses this stage, and BuildKit skips it. It is the line dependabot's docker ecosystem reads to propose a restic
# release. When it does, run `tools/supply-chain/scan-images.sh restic/restic:<version>` on the pulled image: if it is
# clean, copy `/usr/bin/restic` from here again and delete `restic_builder`; if not, move `RESTIC_VERSION`, its checksum
# and the x/net line below to the same release.
FROM restic/restic:0.20.0@sha256:93999df80d4ac6cb148e82d2ef1fe6a81996f17ff535e772723538211b31555a AS restic_release

# The source is the release tarball, held to the checksum in the release's signed SHA256SUMS. Modules are verified
# against the tarball's go.sum, and the one moved here against the Go checksum database. The tag beside the digest is
# what lets dependabot's docker ecosystem propose a Go release instead of following `latest`.
FROM golang:1.27.5-alpine@sha256:8a75a689dd0c842764e6df05ff6d8a06fd2c2824f3668352f747bef28e6b39fa AS restic_builder

ARG RESTIC_VERSION=0.20.0
ADD --checksum=sha256:7def5bbe05e62640f7b030b865b6f304701fd876f7836f5a6a603b56e1f4e30a \
	https://github.com/restic/restic/releases/download/v${RESTIC_VERSION}/restic-${RESTIC_VERSION}.tar.gz /tmp/restic.tar.gz

WORKDIR /src

# The release's own build tags minus `selfupdate`: the binary of an immutable image has nothing to update.
RUN <<-EOF
	set -eux
	tar -xzf /tmp/restic.tar.gz --strip-components=1
	export CGO_ENABLED=0 GOTOOLCHAIN=local GOFLAGS=-trimpath
	go get golang.org/x/net@v0.64.0
	go build -tags disable_grpc_modules -ldflags "-s -w" -o /usr/local/bin/restic ./cmd/restic
	restic version
EOF

# Composer, pinned by tag and digest. The version writes `composer.lock`'s format (`plugin-api-version`, `published-time`),
# so it must match the one that wrote the committed lock: an unpinned install takes whatever was current when the layer
# was cached, and a stale one rewrites the lock's header on every `composer update`.
FROM composer/composer:2.11.4-bin@sha256:d3e0428ae2845c9a97ffc106720a3eacd8316729f976b760b29c226a84fce6af AS composer_upstream

# Base FrankenPHP image
FROM frankenphp_upstream AS frankenphp_base

SHELL ["/bin/bash", "-euxo", "pipefail", "-c"]

WORKDIR /app/api

VOLUME /app/api/var/

# persistent deps
RUN <<-EOF
	apt-get update
	apt-get install -y --no-install-recommends \
		curl \
		file \
		git
	install-php-extensions \
		apcu \
		bcmath \
		exif \
		gd \
		intl \
		opcache \
		pdo_pgsql \
		sodium \
		zip \
		ctype \
		curl \
		fileinfo \
		iconv \
		xml
	rm -rf /var/lib/apt/lists/*
EOF

COPY --from=composer_upstream --link /composer /usr/local/bin/composer

# https://getcomposer.org/doc/03-cli.md#composer-allow-superuser
ENV COMPOSER_ALLOW_SUPERUSER=1

ENV PHP_INI_SCAN_DIR=":$PHP_INI_DIR/app.conf.d"

###> recipes ###
###> doctrine/doctrine-bundle ###
RUN install-php-extensions pdo_pgsql
###< doctrine/doctrine-bundle ###
###< recipes ###

COPY --link --from=restic_builder /usr/local/bin/restic /usr/local/bin/restic
COPY --link frankenphp/conf.d/10-app.ini $PHP_INI_DIR/app.conf.d/
COPY --link --chmod=755 frankenphp/docker-entrypoint.sh /usr/local/bin/docker-entrypoint
COPY --link frankenphp/Caddyfile frankenphp/worker.Caddyfile /etc/frankenphp/

ENTRYPOINT ["docker-entrypoint"]

HEALTHCHECK --start-period=60s CMD curl -f http://localhost:2019/metrics || exit 1
CMD [ "frankenphp", "run", "--config", "/etc/frankenphp/Caddyfile" ]

# Dev FrankenPHP image
FROM frankenphp_base AS frankenphp_dev

ENV APP_ENV=dev
ENV XDEBUG_MODE=off
# Scoped: a bare `watch` recursively watches the whole CWD (/app/api) including var/,
# whose cache churn during test runs can crash the watcher (→ core dump + restart).
ENV FRANKENPHP_WORKER_CONFIG="watch /app/api/src/**/*.php"

# dev dependencies
RUN <<-EOF
	mv "$PHP_INI_DIR/php.ini-development" "$PHP_INI_DIR/php.ini"
	apt-get update
	apt-get install -y --no-install-recommends \
		aggregate \
		curl \
		dnsmasq \
		dnsutils \
		iproute2 \
		ipset \
		iptables \
		jq \
		sudo
	install-php-extensions xdebug
	rm -rf /var/lib/apt/lists/*
	useradd -m -s /bin/bash nonroot
	echo "nonroot ALL=(ALL) NOPASSWD:ALL" > /etc/sudoers.d/nonroot
	git config --system --add safe.directory /app/api
EOF

COPY --link frankenphp/conf.d/20-app.dev.ini $PHP_INI_DIR/app.conf.d/

CMD [ "frankenphp", "run", "--config", "/etc/frankenphp/Caddyfile", "--watch" ]

# Builder for the prod FrankenPHP image
FROM frankenphp_base AS frankenphp_prod_builder

ENV APP_ENV=prod

RUN mv "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini"

COPY --link frankenphp/conf.d/20-app.prod.ini $PHP_INI_DIR/app.conf.d/

# prevent the reinstallation of vendors at every changes in the source code
COPY --link composer.* symfony.* ./
RUN composer install --no-cache --prefer-dist --no-dev --no-autoloader --no-scripts --no-progress

# copy sources
COPY --link --exclude=frankenphp/ . ./

RUN <<-EOF
	mkdir -p var/cache var/log var/share
	composer dump-autoload --classmap-authoritative --no-dev
	composer dump-env prod
	composer run-script --no-dev post-install-cmd
	if [ -f importmap.php ]; then
		php bin/console asset-map:compile
	fi
	chmod +x bin/console; sync
EOF

# Collect shared libraries needed by FrankenPHP and PHP extensions
# hadolint ignore=SC3054,DL4006
RUN <<-'EOF'
	apt-get update
	apt-get install -y --no-install-recommends libtree
	mkdir -p /tmp/libs
	BINARIES=(frankenphp php file)
	for target in $(printf '%s\n' "${BINARIES[@]}" | xargs -I{} which {}) \
		$(find "$(php -r 'echo ini_get("extension_dir");')" -maxdepth 2 -name "*.so"); do
		libtree -pv "$target" 2>/dev/null | grep -oP '(?:── )\K/\S+(?= \[)' | while IFS= read -r lib; do
			[ -f "$lib" ] && cp -n "$lib" /tmp/libs/
		done
	done
	sed -i 's/opcache.preload_user = root/opcache.preload_user = www-data/' "$PHP_INI_DIR/app.conf.d/20-app.prod.ini"
	rm -rf /var/lib/apt/lists/*
EOF

# Prod FrankenPHP image
FROM debian:trixie@sha256:db311a288aef4e4e0a3c2c1de9a948150774c7a16ac449fc117c899faff8902c AS frankenphp_prod

SHELL ["/bin/bash", "-euxo", "pipefail", "-c"]

ENV APP_ENV=prod
ENV PHP_INI_SCAN_DIR=":/usr/local/etc/php/app.conf.d"

COPY --from=frankenphp_prod_builder /usr/local/bin/frankenphp /usr/local/bin/frankenphp
COPY --from=frankenphp_prod_builder /usr/local/bin/php /usr/local/bin/php
COPY --from=frankenphp_prod_builder /usr/local/bin/docker-php-entrypoint /usr/local/bin/docker-php-entrypoint
COPY --from=frankenphp_prod_builder /usr/local/lib/php/extensions /usr/local/lib/php/extensions
COPY --from=frankenphp_prod_builder /tmp/libs /usr/lib

COPY --from=frankenphp_prod_builder /usr/local/etc/php/conf.d /usr/local/etc/php/conf.d
COPY --from=frankenphp_prod_builder /usr/local/etc/php/php.ini /usr/local/etc/php/php.ini
COPY --from=frankenphp_prod_builder /usr/local/etc/php/app.conf.d /usr/local/etc/php/app.conf.d

COPY --from=frankenphp_prod_builder /etc/frankenphp/Caddyfile /etc/frankenphp/Caddyfile
COPY --from=frankenphp_prod_builder /etc/frankenphp/worker.Caddyfile /etc/frankenphp/worker.Caddyfile

# CA certificates for TLS, file/libmagic for Symfony MIME type detection
COPY --from=frankenphp_prod_builder /etc/ssl/certs/ca-certificates.crt /etc/ssl/certs/ca-certificates.crt
COPY --from=frankenphp_prod_builder /usr/bin/file /usr/bin/file
COPY --from=frankenphp_prod_builder /usr/lib/file/magic.mgc /usr/lib/file/magic.mgc

# The erasure ledger's client: the erase request, the completion sweep and the restore command all run PHP and shell out
# to it (a static binary, so nothing else needs copying beside it)
COPY --from=restic_builder /usr/local/bin/restic /usr/local/bin/restic

ENV XDG_CONFIG_HOME=/config XDG_DATA_HOME=/data

RUN <<-EOF
	apt-get update
	apt-get install -y --no-install-recommends curl
	rm -rf /var/lib/apt/lists/*
	mkdir -p /data/caddy /config/caddy
	chown -R www-data:www-data /data /config
	# The image-storage mount point, owned before anything mounts over it. Docker seeds a new named volume
	# from the ownership of the directory already in the image, so without this the volume arrives owned by
	# root and the unprivileged runtime user cannot write a single byte into it.
	mkdir -p /app/storage
	chown www-data:www-data /app/storage
	# The evidence-storage mount point (`document_storage`), owned for the same reason.
	mkdir -p /app/documents
	chown www-data:www-data /app/documents
	# Caddy's access-log volume mount point, owned for the same reason: Caddy creates the file but cannot
	# create its directory as the unprivileged user, and fails to start without it.
	mkdir -p /var/log/caddy
	chown www-data:www-data /var/log/caddy
	# Remove setuid/setgid bits
	find / -perm /6000 -type f -exec chmod a-s {} + 2>/dev/null || true
EOF

COPY --link --exclude=var --from=frankenphp_prod_builder /app/api /app/api
COPY --chown=www-data:www-data --chmod=700 --from=frankenphp_prod_builder /app/api/var /app/api/var

COPY --link --chmod=755 frankenphp/docker-entrypoint.sh /usr/local/bin/docker-entrypoint

VOLUME /app/api/var/

USER www-data

WORKDIR /app/api

ENTRYPOINT ["docker-entrypoint"]

HEALTHCHECK --start-period=60s CMD curl -f http://localhost:2019/metrics || exit 1
CMD [ "frankenphp", "run", "--config", "/etc/frankenphp/Caddyfile" ]
