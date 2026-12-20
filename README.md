# Fight Laravel Starter

Public Laravel application composition for Fight Common and Fight AccessControl. Public source does not imply
a release, Packagist publication, template enablement, or create-project distribution.

## Local development

Prerequisites: Git, a [verified Agent OS tooling installation](docs/engineering/LOCAL_TOOLING.md#shared-php-rollout-boundary),
and Docker with Compose for application work. The Laravel wrappers need neither system PHP nor Python.
Guarded source removal requires macOS or Linux.
Planning and archive commands need only Git and the managed tooling. For application setup, explicitly select
application verification. On a cache miss it prepares PHP 8.5/Node build images, installs the locked Composer
and npm dependencies, and builds frontend assets. System PHP and Node are not required. Image-building
commands explicitly pull base images and need registry access even with a warm cache; a failed pull stops the command.

```sh
./bin/build --full         # Select application setup and verification; reuse qualifying evidence
./bin/up                    # Build and start or refresh the local application
./bin/artisan about
./bin/phpunit               # Focused application test run through Pest
./bin/down                 # Stop the stack
```

The application is available at http://127.0.0.1:18084/ while Compose is running. The Compose APP_KEY is a
local-development placeholder, not a production secret. Run Laravel CLI commands through `./bin/artisan`.
Use `./bin/composer install` to restore the committed PHP lock; dependency updates are explicit maintenance,
not normal setup. Optional frontend development uses host Node and `npm --prefix client ci` followed by
`npm --prefix client run dev`.

`./bin/build` is the canonical noninteractive gate. CI runs it at the exact starter revision after
[verifying and installing the selected supplier kit](docs/engineering/LOCAL_TOOLING.md#hosted-tooling-setup).
[Planning-only verification](docs/engineering/LOCAL_TOOLING.md#select-verification) can skip application work
when the installed kit supports the selector. A planning-only pass does not prepare the application.
Use `./bin/build --force` when you need a fresh application run rather than reuse.

### Container security and worktree isolation

Pinned baselines are PHP **8.5.14** (CLI and FPM), Node **24.22.1** (build tooling), and NGINX **1.30.6**.
Dockerfiles pin patch versions; `--pull` refreshes those tags but does not advance to future patch versions.
After pulling an updated pin into your checkout, run `./bin/build --full` to refresh CLI tooling and install the locks,
then run `./bin/up` (with the worktree selector below if applicable) to rebuild and replace affected services.
A passing build alone does not replace running FPM workers. This local workflow does not deploy or restart production.

Use [local tooling](docs/engineering/LOCAL_TOOLING.md) for explicit main/worktree selection, dynamic loopback
ports, cached gate evidence and guarded teardown. Inside a registered worktree start with
`./bin/up --worktree "$PWD"`; inspect `./bin/runtime docker compose ps` for its port. The ordinary main stack
uses port 18084; opting into [private HTTPS tools](docs/engineering/LOCAL_TOOLING.md#private-browser-tools)
replaces the direct app port for that startup.
The wrapper selects Compose files/project itself; ambient project/file overrides do not redirect it. Build,
test, coverage and Composer image tags use the selected checkout's project.

Local PostgreSQL runs privately in each checkout and keeps development data across ordinary down/up. See
[PostgreSQL setup and disposable integration data](docs/engineering/LOCAL_TOOLING.md#checkout-postgresql)
for the explicit test connection, disposal, and deployment settings. Startup does not run migrations or
invite anyone. To invite the first administrator explicitly, follow the [operator runbook](docs/engineering/FIRST_ADMIN_INVITATION.md).
It explains durable recovery and private Mailpit capture. The [account workspace guide](docs/engineering/ACCOUNT_WORKSPACE.md)
explains browser activation, sign-in, session restoration and the HTTPS configuration.

## Disposable command lifecycle

`./bin/exec COMMAND ...` and `./bin/artisan ...` retain explicit auto-removed one-off application commands.
With no explicit command the entrypoint retains FPM startup. Compose init forwards interruption signals and
reaps children. CLI build-image commands keep their existing dependency/coverage environment and now carry
native project ownership labels. Finish the owning command before recording final outcomes; retain unique
work and verify actual runtime absence after teardown. No release or deployment is performed.

## Package integration and verification

Composer locks Fight Common **1.5.3** and Fight AccessControl **0.11.1** from published packages. Laravel owns
local composition; do not copy package Domain/Application code or introduce a Fight Laravel package.
[TASK-00014](planning/tasks/00014-TASK.md) records the exact lock and the trusted in-process admin session
admission boundary. [Admin session persistence](docs/engineering/ADMIN_SESSION_PERSISTENCE.md) describes how the
real handlers use PostgreSQL and commit revocation together with restricted audit. [TASK-00017](planning/tasks/00017-TASK.md)
adds two protected routes to list and revoke another user's sessions. The [1.4/0.8 handoff](planning/wayfinder/fight-package-baseline-1.4-0.8.md)
describes the earlier baseline. No complete-platform support certification is promised.

The existing credential boundary requires explicit `FIGHT_HMAC_PUBLIC`, hex-encoded `FIGHT_HMAC_PRIVATE`, and
hex-encoded `FIGHT_JWT_SECRET` when those services are used. Use independent secure keys of the required length
for the selected algorithm. Missing credentials fail closed; `.env.example` intentionally has no defaults.
The homepage needs none of them. The protected session routes use separate `FIGHT_ACCESS_*` bearer verification
settings and fresh permission checks. Those routes do not issue tokens or set cookies; the separate account
routes do. Persistent HMAC replay prevention is not implemented.

Tests prove the homepage, retained credential/key/time-window behavior, and the default Laravel transaction
connection's commit/rollback outcomes. The gate enforces exact **100% statement coverage of `app/`**, without
coverage exclusions added for this cutover. That is combined integration/functional coverage, not a unit-suite
claim. The [required Unit-only line policy](planning/agents/domain.md#test-quality-and-suite-balance) is not yet enforced by that combined gate. Tools, wrappers, architecture rules, and documentation are verified through their owning commands and
inspection rather than product-suite meta-tests.

## Planning

[Planning](planning/README.md) names local authority; the [TASK Board](planning/tasks/BOARD.md) gives execution
order for **EPIC → TICKET → TASK**. The [Laravel workflow binding](planning/agents/workflow-binding.md)
explains how to resolve shared skills and canonical Review/QA evidence. After planning edits run
`./bin/planning-check --write`, then
`./bin/planning-check`. The build runs that offline check before expensive preparation; generated Board and
Roadmap execution summaries cannot silently drift from record status, priority or readiness.

[Land closeout](planning/CONVENTIONS.md#publication-closeout) owns accepted TASK/current-doc closure, exact live
own-PR/default/head/remote validation and eligible owned local Git/Docker/storage retirement. Human merge
remains separate, without a tracked pending-merge queue or recurring post-merge planning chore. Keep live
results in ignored delivery evidence and the actual PR; preserve historical acceptance/publication. Planning
checks remain offline and never infer merge or acceptance. Legacy certification is history, not a gate.

See [local Docker, worktree and build-cache operations](docs/engineering/LOCAL_TOOLING.md) for explicit main/worktree selection, guarded teardown and fresh versus reused gate evidence.
