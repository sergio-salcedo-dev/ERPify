# syntax=docker/dockerfile:1

# The page renderer of the Documents preview (compose service `renderer`): poppler's `pdftoppm` behind a small TCP
# server. It decodes documents an uploader chose, so it is built to hold nothing worth taking: no secret, no
# environment, no key, no database driver, no HTTP client, and (compose.prod.yaml) no route out.
#
# The base is pinned by digest and watched by dependabot (`/renderer`); the packages below float within it.
FROM debian:trixie@sha256:db311a288aef4e4e0a3c2c1de9a948150774c7a16ac449fc117c899faff8902c AS renderer

SHELL ["/bin/bash", "-euxo", "pipefail", "-c"]

# poppler-utils renders; python3 runs the server (standard library only); the fonts are what a PDF that embeds none
# falls back to, and their cache is built here because the root filesystem is read-only at run time.
RUN <<-EOF
	apt-get update
	apt-get install -y --no-install-recommends poppler-utils python3 fontconfig fonts-dejavu-core fonts-liberation
	rm -rf /var/lib/apt/lists/*
	fc-cache -f
	useradd --system --uid 10001 --user-group --no-create-home --home-dir /nonexistent --shell /usr/sbin/nologin renderer
	mkdir -p /work
	chown renderer:renderer /work
EOF

COPY --chmod=0555 render_server.py /usr/local/bin/render-server

USER 10001:10001
WORKDIR /work
EXPOSE 3320

HEALTHCHECK --interval=10s --timeout=5s --retries=6 --start-period=5s CMD ["/usr/local/bin/render-server", "--probe"]

ENTRYPOINT ["/usr/local/bin/render-server"]
