# Runbook — cloud agent session

An ephemeral cloud container reaches ERPify's local gates with one command, from any checkout or worktree:

```bash
make cloud.bootstrap                   # c='--no-verify' skips the proofs
```

It exits 0 only when every step and every proof passed, 1 with the list of what did not, and 2 outside a cloud
session (no session CA bundle or no `HTTPS_PROXY`). It is safe to run again at any time, and worth running again after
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
| `docker build` stops at `#syntax=docker/dockerfile:1` | Docker Hub's token endpoint sometimes refuses the daemon (403). |
| The live-stack probes fail in a whole-suite run (`The probe's own session is not listed`) | Not Caddy, TLS or the absent PWA: they pass on an API-only stack. The FrankenPHP workers were serving from a compiled `var/cache/dev/Container…` directory that another debug compile had replaced, so the route answered 500 (`Failed opening required`). Run `make docker.restart`, then the probe. |
| `messenger_worker` boot-loops after a merge (`ArgumentCountError`, then `The document storage refused the boot probe`) | Its private compiled container predates a changed constructor and is never checked for freshness. The storage is fine. `make docker.worker.cache.reset`, then bring the stack up; the bootstrap does both. |

## What the bootstrap does

1. Installs `shellcheck` (`pip install shellcheck-py`, then apt).
2. Starts `dockerd` when none answers. It never restarts, stops or prunes a running one.
3. Writes `~/.config/erpify/compose.cloud-session.yaml`, which `make/config.mk` layers on the dev stack when it exists.
   Image builds get the host network and the agent proxy as BuildKit's predefined arguments; the containers get the CA
   bundle as a read-only mount plus `SSL_CERT_FILE` (`NODE_EXTRA_CA_CERTS` for the PWA).
4. Builds the PHP image from `api/Dockerfile` as committed, `apcu` and `xdebug` included. When the compose build
   fails, it retries with BuildKit's built-in frontend and says so.
5. Drops the worker's compiled container and brings up `php`, `messenger_worker`, `database` and `mailpit`; the
   entrypoint runs `composer install`.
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

## What is still different here

- **Host Node is 22** and `pwa/package.json` asks for 24 or 26. Vitest, ESLint, dependency-cruiser and `tsc` run on it,
  but CI is the arbiter. `make docker.up.wait` builds and starts the PWA container, which has the right version.
- **`make composer.check.advisories` cannot run**: its checker image is started outside Compose and trusts no session
  CA. CI's static job runs it.
- **The bootstrap does not exercise** Playwright, `make php.scanner.integration`, `make php.renderer.integration` or a
  production image build. A green says nothing about them.
- **`ConstantTimeAuthBranchingBenchmarkTest` measures timing** and can red while other suites share the CPUs. Run it
  alone before reading it as a regression.
