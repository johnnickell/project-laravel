# Local Docker, worktrees and verification

Agent OS owns the selected checkout, Compose project, shared HTTPS and retirement. Laravel owns the Compose
model, dependency setup, application commands and checks. Use the installed [project environments runbook][project]
for lifecycle actions and the [Laravel workflow binding](../../planning/agents/workflow-binding.md) for evidence.
The host needs Git and the installed tooling, not system PHP, Node or Python. Application work needs Docker
with Compose v2, rsync in the build image, and registry and dependency access.

## Select the checkout

Use the bound `fight_project` tool in Pi. At a shell, use the installed command and the actual assigned TASK:

```sh
fight-project project-laravel up TASK-NNNNN
fight-project project-laravel status TASK-NNNNN
fight-project project-laravel logs TASK-NNNNN
fight-project project-laravel stop TASK-NNNNN
```

Use explicit `--main` instead of a TASK for the canonical checkout. For application wrappers, run from the
selected checkout and export `PROJECT_LARAVEL_TASK=TASK-NNNNN` for a linked checkout. The wrappers bind their
physical working directory to the command; leaving the TASK unset in a worktree cannot select main. From main,
`./bin/up` starts the stack and `./bin/down` **pauses** it. With `PROJECT_LARAVEL_TASK` set the wrappers delegate
for that TASK; `bin/down` still means `stop`, not retirement. Old selector and retirement flags are not accepted.
Do not use ambient Compose variables to select another project or file.

`up` builds the selected images, reusing Docker layers, and runs the dependency service before the app. It
prints the actual loopback HTTP port. The port is dynamic unless you explicitly request a free one with
`PROJECT_LARAVEL_HTTP_PORT` (for example `18084` on main). A TLS binding is never inferred from that port; use
only HTTPS URLs returned by `up`. An unenrolled run can be ready with no shared route. Stopping retains
PostgreSQL, Redis and Mailpit data, the binding for later use, and the checkout.

Composer, Pest and coverage run in the selected `build` service; `exec` and `artisan` run in `api`. Commands
are noninteractive and pass status and output back to the caller. For example:

```sh
./bin/exec php-fpm --version
./bin/artisan about
./bin/composer validate --strict
./bin/phpunit --filter Invite
```

Startup does not migrate, import data, invite anyone or expose private tool ports. If a local cache path is not
writable, inspect the selected path and its parents. Do not change its owner or mode as part of normal startup.

### Local runtime flow

**Existing implementation.** Laravel `fc47739f9c20df9d81c27e41246cb866468294be` and Agent OS
`a3d4bd3651948b41ecb7495043f4464a127aeb8b`. Dotted arrows show the direction of runtime actions;
numbered labels show startup order. The gate and retirement are separate invocations.

```mermaid
flowchart TD
    Agent[Pi assignment or explicit TASK] -.->|Select TASK and action| Shared[Agent OS fight-project]
    Shared -.->|1 Start and wait| Compose[Laravel compose.yaml]
    Compose -.->|2 Run locked dependency install| Prepare[Laravel dependencies service]
    Prepare -.->|3 Allow dependent services to start| Services[Laravel API and build services]
    Shared -.->|4 Verify HTTPS after readiness if enrolled| Ingress[Agent OS IngressPreview]
    Build[Laravel offline comparison] -.->|If application selected, run via shared exec| Checks[Fresh checks in Laravel build service]
    Shared -.->|On authorized down, tear down runtime then retire| Retirement[Agent OS ProjectRetirement]
```

| Flow | Implementation trace |
| --- | --- |
| TASK → shared command → Compose | `fight_project` invokes the installed launcher on the assignment. [`ProjectEnvironment::run`][environment] resolves the target and calls `ProjectCompose::run` → [`ProjectCompose::start`][compose-start], which runs Compose `up --wait` on the selected model. |
| Compose → dependency install → services | [`compose.yaml`](../../compose.yaml) runs `scripts/prepare-dependencies` in `dependencies`. API and build use `service_completed_successfully`, so they wait for its successful exit. |
| Shared command → HTTPS | [`ProjectCompose::start`][compose-start] runs the readiness hook before calling `IngressPreview::start` with the selected binding. The Laravel [profile](../../etc/local-tooling.json) declares `server`, `app-network` and HTTP port 80. |
| Offline comparison → checks (indirect) | [`build-verification.php`](../../scripts/build-verification.php) validates planning and returns early for planning-only. Otherwise [`run-application-gate`](../../scripts/run-application-gate) invokes [`project-command`](../../scripts/project-command), which delegates to `fight-project exec … build ./bin/.build-full`. |
| Shared command → retirement | [`ProjectEnvironment::run`][environment] calls `ProjectCompose::run` for scoped teardown before [`ProjectRetirement::finish`][retirement] checks proof and retires the exact binding and eligible source. |

This is a source trace, not a live run or acceptance result. It compresses the shared `exec` hop, and omits the
unenrolled no-route branch, held and resumed retirement, private tool offers and hosted setup/retry.

## Worktree layout support

The [layout declaration](../../.config/fight-worktree-layout) puts new TASK source and runtime in sibling
`<parent>/.worktrees/<main-name>/source/` and `runtime/` directories. Use the exact registered checkout on
resume, including on a forward advance of its branch. The build service mounts the exact Git common directory
read-only; it does not mount the workspace parent. Canonical `.runs/` evidence stays in main, outside disposable
source and runtime. Find reports using the [workflow binding](../../planning/agents/workflow-binding.md#resolve-canonical-evidence),
not a runtime locator or the newest scratch directory. Keep historical manifests, receipts, sessions and links.

## Retire Docker before source

For a new managed assignment, only the authorized owner uses `fight-project project-laravel down TASK-NNNNN`
from **outside** that checkout with the required publication or disposable-QA proof. In Pi use the bound tool.
Agent OS checks and removes that assignment's runtime, binding and disposable volumes, then retires eligible
source and local Git state. A source hold need not block safe runtime teardown; resume only the remaining work
using the same command, installation and assignment. It never retires a peer, external storage, the remote
branch or unpublished source. Main `down` preserves source and volumes. Never bulk-prune or clear a locator to
recover an interrupted operation.

### Cutover and recovery

Existing environments, saved pre-cutover Builds and pending cleanup keep their original tools and state. Finish
on the verified original Pi profile, executable, project revision, PHP pair when recorded, and Docker engine.
Do not apply the new lifecycle to an old allocation, or replay an operation through a second implementation.
A saved session does not select its harness. For rollback, select the verified previous installation and matching
repository revision for **fresh** work. Follow the [shared cutover and recovery procedure][project]. Historical
Laravel adapter instructions and receipt readers are retained in the [pre-cutover revision][legacy], not run by
this checkout. If an original operation cannot resume, retain its data and evidence and escalate to its owner.

## Checkout PostgreSQL

Compose waits for private `postgres:5432/fight_dev` before starting the API. The named development volume
survives stop/restart and main down. It is disposable on an authorized down for a new isolated TASK. No
PostgreSQL port is published. The deployment database is outside these commands; supply its credentials and
SSL mode through deployment configuration, not the local presets.

### Explicit disposable integration database

On a disposable checkout only, opt in to `postgres-test` by adding this local `compose.override.yaml` in the
selected checkout (do not publish it):

```yaml
services:
  postgres-test:
    profiles: !reset []
```

Start that checkout through Agent OS. After setting `PROJECT_LARAVEL_TASK` to its assigned TASK, run:

```sh
TEST_DB_HOST=postgres-test TEST_DB_DATABASE=fight_test ./bin/phpunit tests/Postgres
```

`Tests\Support\DisposablePostgres` checks the exact host, database, login and live `fight_disposable_test`
marker before opening the fixture connection for SQL. The normal testing application stays on in-memory SQLite.
Tests do not use the development connection or `DB_URL`. Run these tests serially. Pause the selected checkout
to discard this server's tmpfs, or authorize retirement of that disposable checkout. Never drop a database on
the development server as a fixture cleanup step.

## Private browser tools

Mailpit and Horizon are off by default on main and in worktrees. Use the matching Agent OS launcher and ingress
supplier that support [managed private tools][project-tools]. On the supplier, follow the grant procedure for
[Mailpit][mailpit-grant] (`--mailpit on`) or [Horizon][horizon-grant] (`--tool horizon --tool-state on`). Select
`--project-root /absolute/canonical/project-laravel` and either `--primary` for main or
`--worktree /absolute/registered/checkout --task TASK-NNNNN` for a linked checkout. Review the exact checkout,
tool URL and grant change before applying. For a running checkout, [stop it before applying][grant-change],
then start the same selection with `fight_project` in a bound Pi session or `fight-project project-laravel up`
with the TASK ID or `--main`. Open only the verified tool URLs returned by `up`; do not construct a hostname.

The [profile](../../etc/local-tooling.json) declares private `mailpit:8025` and `horizon-ui:80`. Horizon workers
stay separate from the dashboard backend, which answers only `/` and `/horizon` paths. It alone sets the server
parameter that admits local requests to Horizon; the application host does not. Neither tool publishes a host
port. The shared supplier owns grants, TLS and routing. For account routes, Laravel checks the primary relay's
read-only identity against the request Host, immediate peer and live Docker DNS before recognizing HTTPS. The
loopback HTTP port does not count as HTTPS. The [separate v3 migration][legacy-v3] is not
part of this setup. Existing pre-cutover environments keep their [original tools][legacy]. QA uses only
authorized fixtures and synthetic mail, and never records captured credentials.

## Shared PHP rollout boundary

Use the verified [Agent OS private PHP kit](../../planning/tasks/00040-TASK.md) and existing `fight-tooling`
launcher. Planning and archive work offline using the active or explicitly selected API 1 pair. Use
`FIGHT_TOOLING_PAIR` to select an exact installed pair, and `FIGHT_TOOLING_LAUNCHER` for a verified private
launcher outside the default store. Missing capability is a hold for the supplier/installation owner.

```sh
./bin/planning-check
./bin/archive-planning tasks TASK-00037 # Preview only
```

### Select verification

`./bin/build` uses the shared verification selector. The local default base is `refs/remotes/origin/develop`;
set `FIGHT_VERIFY_BASE` to the known full comparison base where required. Local selection includes staged,
unstaged and untracked changes. A verified planning-only comparison runs whitespace and offline planning
without Docker, app setup or ingress. Invalid planning or whitespace fails. Mixed, application, empty or
unproved comparisons select fresh application checks. `--full` explicitly selects the same fresh gate.

For local application work, start the selected stack first, then run `./bin/build` from that checkout. Run `up`
again if its dependencies, model or pinned images change. Startup and the gate preserve the dependency and
Docker layer caches; an application pass never reuses a result, receipt or fingerprint. The full gate checks
Composer and Laravel config, runs quality tools and Pest with exact 100% combined statement coverage, builds the
frontend, and boots a no-dev install in private scratch. Gate output streams to the caller; keep logs in the
assigned evidence directory, not in disposable runtime or committed source. On failure keep the allocation for
inspection. For interruption, settle the previous command and rerun on the same assignment; do not switch
runtimes or repin an old recovery record.

### Hosted tooling setup

The [Build workflow](../../.github/workflows/build.yml) checks out the exact candidate with full history, calls
the pinned shared `setup-fight-tooling` action and runs `./bin/build`. Keep the `build` check name and the
operator-managed `FIGHT_TOOLING_KIT` variable with its approved immutable `tag`, `commit` and
`manifest_sha256`; no channel fallback is allowed for this workflow. The action verifies the Linux x86-64 pair
and logs the safe identity. CI compares the PR head to its base, or a push to its before revision. If the push
range cannot be proved, it selects the full gate. The hosted application check owns an ephemeral runner-local
Compose project only, never a TASK runtime or ingress. Planning-only CI does not start it.

Each ordinary Build retry is new verification, not a continuation of prior effects. It selects the approved kit
again through the shared action and does not request artifact access. A job that really resumes prior effects
must opt into the shared linked setup contract (`linked: true` and `actions: read`), restoring that run/job's
exact checkpoint or stopping without substitution. No Laravel checkpoint is written. Match required hosted proof
to the exact A and B subjects and full PR comparison; a local build is not hosted proof.

## Automatic local domain registration

The supplier owns registry state and exact grants. Use its documented `local-domain` plan and apply procedures
to enroll the selected checkout explicitly. Agent OS uses an existing matching binding, if present, to verify and
return shared HTTPS on `up`. It does not enroll or change DNS, certificates, the front door or workstation trust.
Use the selected supplier's procedures for their explicit setup and recovery. A missing URL holds required HTTPS
QA; do not infer it or assume a loopback response qualifies. The [retired v3 TASK][legacy-v3] is historical;
this adoption does not install or promote a registry version.

[legacy-v3]: https://github.com/johnnickell/project-laravel/blob/1f0534e7b0f3effc770ea5e0f97b7cd9c51dd2ca/planning/tasks/00042-TASK.md

[project]: https://github.com/johnnickell/fight-agent-os/blob/422c0f0a9455dfef87f8a4b7172deddb4bfa8edd/docs/engineering/PROJECT_ENVIRONMENTS.md
[project-tools]: https://github.com/johnnickell/fight-agent-os/blob/422c0f0a9455dfef87f8a4b7172deddb4bfa8edd/docs/engineering/PROJECT_ENVIRONMENTS.md#supply-selected-inputs-to-compose
[mailpit-grant]: https://github.com/johnnickell/fight-agent-os/blob/422c0f0a9455dfef87f8a4b7172deddb4bfa8edd/docs/engineering/LOCAL_DOMAINS.md#opt-in-to-a-mailpit-inbox
[horizon-grant]: https://github.com/johnnickell/fight-agent-os/blob/422c0f0a9455dfef87f8a4b7172deddb4bfa8edd/docs/engineering/LOCAL_DOMAINS.md#opt-in-to-a-named-https-tool
[grant-change]: https://github.com/johnnickell/fight-agent-os/blob/422c0f0a9455dfef87f8a4b7172deddb4bfa8edd/docs/engineering/LOCAL_DOMAINS.md#apply-a-tool-grant-change
[legacy]: https://github.com/johnnickell/project-laravel/blob/1f0534e7b0f3effc770ea5e0f97b7cd9c51dd2ca/docs/engineering/LOCAL_TOOLING.md
[environment]: https://github.com/johnnickell/fight-agent-os/blob/a3d4bd3651948b41ecb7495043f4464a127aeb8b/scripts/Runtime/ProjectEnvironment.php#L34
[compose-start]: https://github.com/johnnickell/fight-agent-os/blob/a3d4bd3651948b41ecb7495043f4464a127aeb8b/scripts/Runtime/ProjectCompose.php#L240
[retirement]: https://github.com/johnnickell/fight-agent-os/blob/a3d4bd3651948b41ecb7495043f4464a127aeb8b/scripts/Runtime/ProjectRetirement.php#L78
