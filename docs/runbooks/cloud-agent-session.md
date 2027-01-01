# Runbook — cloud agent session

An ephemeral cloud container reaches ERPify's local gates with one command, from any checkout or worktree:

```bash
make cloud.bootstrap                   # c='--no-verify' skips the proofs
```

**Run it in the background in a new container**: the first image build, with nothing cached, was measured at 14 min 14 s;
a rebuild without cache with the base images present took under eight, proofs included, and later runs reuse the layers. It exits 0 when every step it ran passed, 1
with the list of what did not, and 2 outside a cloud session (no session CA bundle or no `HTTPS_PROXY`), where it also
removes an overlay an earlier session left. `--no-verify` ends "stack ready, NOT proven". It restarts this checkout's
`php` and `messenger_worker`. It is safe to run again at any time, and worth running again after
the container was resumed, because the proxy's port changes, and in each new worktree, whose private image tag it builds
from cache. **Do not work around a red step with a patched Dockerfile or by skipping a gate**: an image
without `apcu` makes `composer.check.missing-deps` fail before it checks anything, and once hid an undeclared package.

## What the environment changes

| Symptom | Measured cause |
|---------|----------------|
| `pecl install` fails in the image build (`No releases available for package "pecl.php.net/apcu"`) | Two causes, one behind the other. Traffic from Docker's bridge leaves through an egress gateway that re-terminates TLS with its own CA, which nothing in the container trusts. With the CA trusted it still fails: the gateway answers HTTP/1.0 with `426 Upgrade Required`, and PEAR downloads over HTTP/1.0. The agent proxy on the host's loopback accepts it. |
| Composer or npm inside a container: `self-signed certificate in certificate chain` | The same gateway CA. Composer needs no proxy, only the trust anchor. |
| `composer.check.missing-deps`: `Extension "apcu" does not exist` | The hand-patched image agents used in place of the one that could not be built. |
| The PWA image does not build | The same TLS failure at `npm install -g npm@…`. |
| The image build fails with `Connection to the proxy failed: Connection refused` | The proxy changes port when the container resumes. PEAR stored the old one in `/root/.pearrc`, in a cached layer, and prefers it to the build argument. The bootstrap retries without cache. |
| `docker build` stops at `#syntax=docker/dockerfile:1` | Docker Hub refuses the daemon: 403 from its token endpoint, 429 on pulls. A daemon started with `--registry-mirror=https://mirror.gcr.io` avoids both. |
| The live-stack probes fail in a whole-suite run (`The probe's own session is not listed`) | Not Caddy, TLS or the absent PWA: they pass on an API-only stack. The FrankenPHP workers were serving from a compiled `var/cache/dev/Container…` directory that another debug compile had replaced, so the route answered 500 (`Failed opening required`). Run `make docker.restart`, then the probe. |
| `messenger_worker` boot-loops after a merge (`ArgumentCountError`, then `The document storage refused the boot probe`) | Its private compiled container predates a changed constructor and is never checked for freshness. The storage is fine. `make docker.worker.cache.reset`, then bring the stack up; the bootstrap does both. |

## What the bootstrap does

1. Installs `shellcheck` (`pip install shellcheck-py`, then apt).
2. Starts `dockerd`, with `mirror.gcr.io` as registry mirror (images stay pinned by digest and Docker Hub stays the
   fallback), when none is running. It never restarts, stops or prunes a running one: it says so when that one does not
   answer, has no mirror, or uses another proxy than the session's.
3. Writes `~/.config/erpify/compose.cloud-session.yaml`, which `make/config.mk` layers on the dev stack when it exists.
   Image builds get the host network and the agent proxy as BuildKit's predefined arguments; the containers get the CA
   bundle as a read-only mount plus `SSL_CERT_FILE` and `GIT_SSL_CAINFO` (`NODE_EXTRA_CA_CERTS` for the PWA). **There is
   one overlay per machine**: every checkout whose `make/config.mk` knows it layers it, so the next `up` in another
   worktree recreates that worktree's containers.
4. Builds the PHP image from `api/Dockerfile` as committed, `apcu` and `xdebug` included. When the build fails it
   retries without cache, then with BuildKit's built-in frontend, which helps only when the base images are already cached.
5. Drops the worker's compiled container, stops `php`, and brings up `php`, `messenger_worker`, `database` and
   `mailpit`; the entrypoint reinstalls `vendor/` when the lock changed.
6. `make db.test.prepare`.
7. Proves it: `make composer.check.missing-deps` and the four live-stack probes.

**The CA is a trust anchor for one container and must stay there.** It is mounted, never copied into an image. The
overlay lives outside every checkout, so no `git add` can reach it, and `ENV=prod`, `ENV=staging` and CI never layer it.
The images are local dev tags: PEAR records the proxy's loopback address in `/root/.pearrc`, so do not push one. TLS
verification stays on everywhere; `COMPOSER_DISABLE_TLS`, `NODE_TLS_REJECT_UNAUTHORIZED=0` and an insecure registry are
not fixes.

Discarded: a second Dockerfile (it drifts, and it is what hid the missing package); a build argument or secret in
`api/Dockerfile` (it puts one environment's network in the file production builds from, and trusting the CA does not cure the
426 anyway); host networking for the running containers (it collides across worktrees).

Undecided, and the owner's call: running the bootstrap from a `SessionStart` hook. It would leave no cloud session
without a stack, and every cold container would pay the first image build before its session starts.

## What is still different here

- **Unproven**: pulling every base image from an empty Docker, and starting the real `dockerd` from the script. That
  branch was exercised only with stub binaries, because the daemon it was developed beside was in use. The first run in
  a new container is the proof; if it fails, read `~/.local/state/erpify-cloud-session/dockerd.log`.
- **Host Node is 22** and `pwa/package.json` asks for 24 or 26. Vitest, ESLint, dependency-cruiser and `tsc` run on it,
  but CI is the arbiter. `make docker.up.wait` builds and starts the PWA container, which has the right version.
- **`make deps.audit` cannot run** (it answers "no verdict"): its containers trust no session CA. The same two questions
  are `make composer c='audit --locked'` and `npm audit --package-lock-only` in `pwa/` on the host; CI's
  `dependency-audit.yml` runs the target.
- **The bootstrap does not exercise** Playwright, `make php.scanner.integration`, `make php.renderer.integration` or a
  production image build. A green says nothing about them.
- **`ConstantTimeAuthBranchingBenchmarkTest` measures timing** and can red while other suites share the CPUs. Run it
  alone before reading it as a regression.
