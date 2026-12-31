# Fight Laravel Starter

Public Laravel application composition for Fight Common and Fight AccessControl. Public source does not imply
a release, Packagist publication, template enablement, or create-project distribution.

## Local development

Use Git and a [verified Agent OS tooling installation](docs/engineering/LOCAL_TOOLING.md#shared-php-rollout-boundary).
Planning is offline. Application work also uses Docker with Compose; host PHP, Python and Node are not required.
For main:

```sh
./bin/up          # Build images, install locked dependencies and start services
./bin/artisan about
./bin/build --full # Run planning and application checks fresh
./bin/down        # Pause; keep data for restart
```

Use the loopback port or verified HTTPS URL reported by startup. The Compose APP_KEY is a local placeholder,
not a production secret. `./bin/composer` and `./bin/phpunit` run in the selected runtime. CI runs the same
canonical `./bin/build` at the exact candidate with the [approved kit](docs/engineering/LOCAL_TOOLING.md#hosted-tooling-setup).
[Planning-only verification](docs/engineering/LOCAL_TOOLING.md#select-verification) needs no application startup.

### Container security and worktree isolation

Pinned baselines are PHP **8.5.14** (CLI and FPM), Node **24.22.1** (build tooling), and NGINX **1.30.6**.
Dockerfiles pin patch versions; `--pull` refreshes those tags but does not advance to future patch versions.
After a pin changes, run startup again before checking the new images. A passing build alone does not replace
FPM workers. This workflow does not deploy or restart production.

For an assigned worktree use `fight-project project-laravel up TASK-NNNNN` (the bound tool in Pi), and set
`PROJECT_LARAVEL_TASK` to that TASK before using application wrappers in its checkout. See
[local tooling](docs/engineering/LOCAL_TOOLING.md) for selection, ports, private tools and authorized retirement.

Local PostgreSQL runs privately in each checkout and keeps development data across pause/restart. See
[PostgreSQL setup and disposable integration data](docs/engineering/LOCAL_TOOLING.md#checkout-postgresql)
for the explicit test connection, disposal, and deployment settings. Startup does not run migrations or
invite anyone. To invite the first administrator explicitly, follow the [operator runbook](docs/engineering/FIRST_ADMIN_INVITATION.md).
It explains durable recovery and private Mailpit capture. The [account workspace guide](docs/engineering/ACCOUNT_WORKSPACE.md)
explains browser activation, sign-in, session restoration and the HTTPS configuration.

## Disposable command lifecycle

`./bin/exec COMMAND ...` and `./bin/artisan ...` run in the already selected API service. Composer and Pest use
the matching build service. No wrapper silently starts a second runtime. Finish application commands before the
owner retires the allocation; leave unique work and canonical evidence in place.

## Package integration and verification

Composer locks Fight Common **2.2.0** and Fight AccessControl **0.13.0** from published packages. Laravel owns
local composition. [TASK-00050](planning/tasks/00050-TASK.md) records the Common validation upgrade;
[TASK-00043](planning/tasks/00043-TASK.md) records the earlier paired adoption.
[TASK-00014](planning/tasks/00014-TASK.md) records the trusted in-process admin session admission boundary. [Admin session persistence](docs/engineering/ADMIN_SESSION_PERSISTENCE.md) describes how the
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

See [local Docker, worktree and verification operations](docs/engineering/LOCAL_TOOLING.md) for recovery and delivery checks.
