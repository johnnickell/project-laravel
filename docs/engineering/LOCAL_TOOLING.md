# Local Docker, worktrees and build evidence

Use Git and the [verified Agent OS launcher](#shared-php-rollout-boundary) for planning, archive, build and runtime.
Laravel's wrappers do not need system PHP or Python. The application gate and runtime use Docker with native
Compose v2 `!override` support and normal dependency access. Worktrunk is needed only for guarded source removal and must support
`remove --foreground --format=json --yes`.

## Planned AccessControl rollout

After Symfony qualification, the [planned AccessControl baseline](ACCOUNT_WORKSPACE.md#planned-accesscontrol-baseline)
aligns Docker, `bin/*` and `scripts/*` while keeping Artisan. It adds host-wide OpenAPI and named-form validation
exports and separate development and production PHP profiles (production for staging). For future rollout, qualify
Laravel's Horizon and cron wiring against the shared target: one scheduler with overlap protection, scalable async
Command and Event workers with one message per PHP process by default, and authorized post-commit Mercure
notifications. This does not replace the current Horizon, cron or private tool instructions below.

## Select the checkout

`bin/up` and `bin/down` without a selector always operate on the canonical main checkout. From an isolated
registered worktree, explicitly select it for lifecycle commands. Tooling, Composer and focused wrappers inside
that worktree select its project automatically. Do not set ambient `COMPOSE_FILE` or `COMPOSE_PROJECT_NAME` to
choose a target; the wrapper selects files, project and environment explicitly.

```sh
./bin/up                                      # Main stack
./bin/down                                    # Main down, named data volumes retained
./bin/up --worktree /absolute/registered/path  # One isolated stack
./bin/down --worktree /absolute/registered/path # Worktree down, named data volumes retained
```

Git registrations resolve paths, branches and unambiguous short names. Ambiguity fails before effects. Each
worktree's project hashes the canonical repository and exact checkout path. A different branch at that
path does not acquire ownership of an existing runtime. Worktree ports bind dynamically on loopback; inspect the actual published port with
`./bin/runtime docker compose ps`. Compose health is not proof of an application/browser journey. No shared
ingress enrollment, custom DNS, certificate enrollment, database migrations or imported main data is implicit.
Already-enrolled local projects maintain their host binding and HTTPS preview during startup as described below.

From the selected isolated checkout prepare dependencies/runtime with:

```sh
./bin/build --full
./bin/up --worktree "$PWD"
./bin/runtime docker run --rm "$(./bin/runtime image-name build)" php --version
./bin/runtime docker compose exec -T api php-fpm --version
./bin/runtime inspect
```

On a fresh checkout, Laravel creates its app cache directories with mode `0755` filtered by the caller's
umask, not the private mask used for runtime state. `up`, `exec` and the build do not change existing
modes or owners. If a previous run or a restrictive umask left a cache path inaccessible to the app account,
check the exact path and its parents on the host before changing anything. Tooling state beneath
`var/worktrees/` remains private.

After a PHP pin changes, run the same sequence. The Dockerfile change invalidates the old build receipt;
use `./bin/build --force` when you deliberately need a fresh application gate for unchanged inputs. The two
version commands check the build CLI image and the running `api` service separately. Both must match the
[PHP pin in the README](../../README.md#container-security-and-worktree-isolation). `bin/up --worktree PATH --build-only`
builds images but does not replace running services. Composer and quality commands retain the local project's
dependency and coverage policy.
Main and worktrees have separate images, networks, source mounts and generated output. The native Git common
directory is mounted read-only so linked-worktree locators function without a metadata copy.

For the checkout-private Redis, Horizon, cron and Mailpit services, see [first administrator setup and
invitation delivery](FIRST_ADMIN_INVITATION.md). Starting these services does not create a user or send a new invitation.

## Worktree layout support

Resolve canonical main from the first Git worktree registration and verify that it and the selected checkout
share the same Git common directory. This works even from a linked subdirectory. Build and Work reuse the exact
registered checkout, including an explicit `--checkout`. Sync follows its existing binding and only allocates
when recreating a removed checkout. Land uses the bound path and runtime, never the current directory as a guess.

The regular [layout declaration](../../.config/fight-worktree-layout) opts new allocations into this layout:

```text
<main-parent>/
  <main-basename>/                        main source, main data and canonical .runs/ evidence
  .worktrees/<main-basename>/
    source/<slug>/                        one Git registration; private app dependencies and assets
    runtime/<compose-project>/            locator, Compose overrides and scratch, browser config, gate output
```

Use a provider that supports `sibling-v1`. For a manual allocation, verify the base, exact empty source slot,
approved branch and effective Worktrunk start hooks, then run
`wt -C "$main" switch --create "$branch" --base develop --path "$checkout" --no-cd`.
Match the returned registration and revision before starting the runtime. Never mount the shared workspace
parent or link through main. The only Git mount is the exact common directory, read-only.

Existing checkouts keep their registered paths and legacy `var/worktrees/<project>/` and `.runs/compose/<project>/`
state. Removing the declaration rolls back only new allocations. Keep the two readers and do not move source or
state. `./bin/runtime inspect --worktree /exact/path` reports the project, runtime and locator for either layout,
including from canonical main after source removal. For a live registration it also reports the branch and
revision. Use the project, TASK, run and revision to recover canonical `.runs/` evidence in a fresh session;
absolute paths and private locator contents stay local. Aliases, a foreign sibling slot or competing state are
holds, not migration instructions.

## Inspect historical run evidence

Use the [workflow binding](../../planning/agents/workflow-binding.md#resolve-canonical-evidence) for new evidence
and recovery after source retirement. A checkout path or runtime locator is not a TASK evidence directory.
Do not change sessions, Docker, browser settings or registrations to make evidence easier to find.

1. Start read-only at the verified canonical base. List only top-level `.runs/` names and entry types without
   following links. Trace writers, readers and exact historical references before inspecting any candidate
   subtree. Record `keep`, `relocate`, `retire` or `unresolved`, with an owner and reason. The last three are
   proposals or holds, not permission. Keep required receipts, independent reports, active locks, worker
   sessions, browser state, registrations, runtime locators and live, shared, private or unknown evidence.
   Older dated and Land paths can still have readers. Age or a completed TASK is not proof of inactivity.
2. For a separately selected, inactive disposable batch, record the exact old/new paths and the identities of
   both parent chains and the original entries in a manifest outside both endpoints. Include modes, SHA-256
   hashes, empty directories and exclusions. Verify each path component without following aliases, including
   symlinked parents and alternate spellings. Record a filesystem identity that survives rename (for example,
   device and inode with reliable evidence against inode reuse). Check Git registrations, live host consumers,
   Docker binds (including stopped containers), permissions and destination collisions. Recheck both paths and
   their recorded identities immediately before moving. Use an atomic same-filesystem rename that fails if the
   destination exists; a separate existence check followed by an overwriting rename is not safe. Hold if identity,
   safe visibility or no-overwrite support cannot be established. Real historical moves or retirement require
   their own approval and verified batch.
3. At settlement, including after interruption, recheck both exact, non-aliased paths and their parent chains
   against the manifest. With an absent destination, the verified original at the source is pending. Declare
   the move settled only when the source is absent and the verified original is at the destination following
   the approved no-overwrite rename. Matching modes and hashes alone do not prove identity. Both endpoints
   present, neither present, or any changed or unprovable identity or contents hold without another move.
   Verify old links through the exact path map, not by adding symlinks or rewriting history. Apply the same
   checks in reverse, verify original identities, modes and hashes, and repeat previews against settled effects
   without proposing new changes.
4. Report inventory, consumer checks, macOS permission checks, Docker down and source retirement separately.
   `ls -lde` ACL checks are part of guarded source removal, not ordinary down. A held or interrupted attempt
   is not a completed cleanup timing. Ordinary down retains named data and browser choices; only separately
   authorized retirement removes qualified state. Never bulk prune or upload scratch.

## Checkout PostgreSQL

`./bin/up` prepares the local PostgreSQL service and waits for it before starting the API. It does not run
migrations or import data. The API connects to `postgres:5432/fight_dev` on the checkout-private network;
there is no host database port or dependency on shared HTTPS. Use `./bin/runtime docker compose ps` to check
health. The checkout-owned `postgres-data` volume (named `<compose-project>_postgres-data`) retains development
data on ordinary down/up. PostgreSQL also mounts an empty `postgres-data-guard` volume read-only. Older
callers that automatically remove worktree volumes refuse when they find this guard; run the updated `down`
from the selected worktree with its absolute selector in that case. On a worktree from the earlier PostgreSQL
trial, run the updated `up` first to attach the guard to the existing data volume without copying or replacing
that data. Do not run an older canonical `down` for an unprotected trial checkout.

```text
One checkout-private Compose network (neither database publishes a host port)

Laravel API / normal commands  --->  postgres       --->  checkout-owned postgres-data volume
Opt-in Laravel test connection --->  postgres-test  --->  tmpfs discarded on stop
```

Only the database paths are shown; HTTP, shared ingress and deployment are outside this view.

Compose provides separate, local-only credentials for development and disposable tests. Never reuse them for
deployment. Inject deployment `DB_CONNECTION=pgsql`, `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME`,
`DB_PASSWORD` and the appropriate `DB_SSLMODE` (or an equivalent `DB_URL`) via deployment configuration and
secret management. Keep credentials out of source, recorded commands and logs. The deployment database is not
managed by these checkout commands.

### Explicit disposable integration database

From the selected checkout, start the separate opt-in server without replacing a running fixture:

```sh
./bin/runtime docker compose --profile postgres-test up -d --no-recreate --wait postgres-test
```

Use `Tests\Support\DisposablePostgres::connect($app)` with a bootstrapped testing application and explicit
`TEST_DB_HOST=postgres-test TEST_DB_DATABASE=fight_test`. Use the returned Laravel connection for all fixture SQL,
including setup and teardown. The helper checks the environment, allowed host and database before opening a
connection, then checks the live database, login and server marker before returning it. It does not consult the
app's default connection or `DB_URL`. When Laravel boots in `testing`, including through Artisan `--env=testing`,
the configured connections are limited to in-memory SQLite even if the API container or a config cache supplies
development settings. The explicit helper builds its connection separately. Do not reuse a cache generated in
`testing` for non-test commands. The existing SQLite test lane stays unchanged; it is not PostgreSQL evidence.

For a standalone identity check before fixture disposal, use the following commands from that same checkout.
A rejected target never reaches the stop command:

```sh
./bin/exec env APP_ENV=testing TEST_DB_HOST=postgres-test TEST_DB_DATABASE=fight_test php -r '
    require "vendor/autoload.php";
    $app = require "bootstrap/app.php";
    $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
    Tests\Support\DisposablePostgres::connect($app);
' && ./bin/runtime docker compose --profile postgres-test stop postgres-test
```

Stopping the exact test service discards its in-memory data directory. It never drops a database on the
persistent development server. Start it again for a clean test database. Run tests serially against that fixture;
do not stop it while another command in the same checkout uses it. Main and other worktrees have separate
projects and do not share either database.

## Two caches with different lifetimes

Docker's ordinary shared builder retains downloaded layers and build cache across worktrees. Lifecycle down
never runs a machine-wide prune, clears a shared builder or force-removes an immutable image ID. Ordinary down
removes project containers and private networks, retaining named development volumes and images. Only explicit
worktree retirement (`./bin/down --worktree PATH --retire`, used by `finish`) also removes qualified task
image tags and named volumes. Retirement removes the PostgreSQL guard last among volumes, so legacy callers
continue to refuse until the data volume is gone. Main data, shared images (including the PostgreSQL base image),
unknown resources and resources with foreign consumers are not disposable. Guard checks include stopped containers.

A normal `bin/build` first runs offline planning validation freshly. Git supplies the application source paths:
tracked files count even if they match an ignore rule, and eligible non-ignored untracked source also counts.
Ignored untracked files, such as `storage/logs/laravel.log`, cannot change source identity. Ordinary planning
record Markdown is checked separately; planning conventions, agent instructions, ADRs, templates and executable
planning inputs remain source inputs. The verifier checks file bytes and modes. It follows source symlinks
only to other eligible source files; an unqualified link or unavailable Git disallows reuse.

For main and legacy checkouts, `var/build.json` points to the original successful receipt and log under
`.runs/build/`. Sibling checkouts keep the pointer, lock, receipt and log under their runtime `build/`,
and the throwaway production copy under runtime `production/`. Identical source alone is not enough: the verifier separately compares the installed Composer
and npm trees, required generated artifacts, and the original receipt and log. It checks the root `.env` and the
settings files that the production Vite build reads in `client/`: `.env`, `.env.local`, `.env.production`, and
`.env.production.local`. The verifier compares their presence and digests for reuse and again after a full gate
before publishing reusable evidence. A dotenv file that is not a readable regular file (for example,
a symlink) disables reuse. The private receipt stores no dotenv values; do not publish the receipt or the values.

The Vite workspace imports the published React Foundation stylesheet and local CSS. It does not scan Blade
templates for utility classes. The verifier already measures the Vite sources and installed npm tree.

Both Composer validation and dependency preparation use `var/cache/composer/` as Composer home. The verifier
checks that home's configuration, auth, global manifests and installed packages before reuse and after the gate.
Only its download cache is excluded. Aliases, custom Composer input locations or unrecognized configuration
that prevent a local proof disable reuse. The receipt stores only a digest of Composer home, not its contents.

Git ignore rules do not constrain the gate's readers. Laravel can load an ignored config file, and Vite can
resolve an explicit import to a file ignored only by host Git. The verifier separately checks the names, modes and
bytes of other Git-ignored untracked files and the repository-local Git exclude file. This includes Laravel's
package, service, event and route manifests under `var/`. It skips gate scratch in `.runs/`, the build pointer
and lock, regenerated Compose state, the throwaway Laravel config cache, npm download artifacts, and ordinary
Laravel log and file-session payloads in their runtime directories.

On a miss, `npm ci` replaces `client/node_modules`. Preparation then uses the locked Laravel Vite plugin to
load the configured fonts into its working cache without building the frontend. The required Vite build still
runs once in the full gate, using those font inputs. The full gate gives PHPStan and PHPUnit fresh,
container-private scratch. Vite's `var/cache/vite` command scratch is also container-private in the gate;
none of these checks reads or replaces its host scratch.

The verifier compares the Laravel and Vite working caches and the host PHPStan and PHPUnit caches before the
full gate (after preparation) and again afterward. This proof is separate from the generated outputs. If a
cache changed or cannot be measured safely, a passing gate reports fresh success but publishes no reusable
evidence. Final cache contents alone do not prove what the tools read. A later hit requires the same cache
state as the original gate.
Source, planning and qualified stable inputs must still pass their final checks. If the initial stable-input proof
is unavailable, the full gate still runs and rechecks source and planning but cannot publish reusable evidence.

Database contents, schema and identity, containers, runtime tools and inherited environment values are not queried
for reuse. Missing, changed or unreadable required evidence cannot qualify a hit. Concurrent builds refuse the
same checkout's lock.

A cache hit skips build preparation, including dependency installation/update and image builds.
On a miss, configured preparation runs first and its resulting dependency contents become the gate inputs.
Laravel installs Composer and npm dependencies once in preparation; the full gate consumes those installed
dependencies. The separate production copy retains its no-dev install to verify production boot.
Pest’s generated mutation-cache directory is a build output, so its first creation does not change the
source fingerprint. Installed dependency code remains covered.
A miss executes the entire existing gate and reports its reason and original exit. `--force` invalidates the
pointer before fresh execution; failures never publish a success. Changing Pi roles or recreating runtime
services does not invalidate an otherwise qualifying receipt. Version 9 requires a new full build under the
updated font preparation and scratch layout. Older receipts remain historical evidence.
Report fresh planning separately from the named original application receipt; a cache hit does not provide
independent Review/QA acceptance or permit publication/merge by itself.

Each runtime locator pins the checkout path, project and runtime directory. It is not a Docker inventory or
worker/PID ledger. Application boot never depends on canonical `.runs/`. Preserve evidence while it is needed,
including gate logs before pruning their disposable output. Keep unique data and unrelated sessions.

## Retire Docker before source

### Trusted local mount checks

For the [shared tooling rollout](../../planning/tasks/00040-TASK.md), use Docker's configured bind sources and
host-backed volume devices and their current physical filesystem relationships. This rule is for trusted local
workstations only. Docker inspection cannot show that a running container still has the original file or directory
open after its mount source was moved or replaced. Stop affected containers before moving their mounted paths.

The shared guard must inspect both running and stopped containers and recheck at the removal boundary. An overlap
(including a detectable alias or a parent mount), unreadable path, unresolved running source or unknown storage
must retain source, generated configuration and the Git registration. A stopped missing source is eligible only
if its resolved ancestry proves separation from all protected paths. Use the same checks for a local volume's
configured host device. Do not execute commands inside a peer to decide whether it is safe to remove a path.
A source hold must not block independently eligible Docker teardown for the exact selected checkout.

Stock `finish` uses the shared guard, including for the exact surviving locator file. Do not use older
unmanaged wrappers: their guard can miss a hard-link alias. If the original receipt lacks the managed identity,
keep the source and locator. Use independently authorized Docker-only teardown where eligible. Never use force
or stop a peer to clear a hold.

### Finish and resume

On macOS and Linux, stock `bin/runtime finish` uses managed PHP from Docker retirement through removal of the
last recovery file. It verifies the exact registration, ref, revision and publication before retiring Docker and
rechecks local identity before the effects. A repeat after verified absence does not reprove publication.
On other hosts, guarded host removal is unsupported: `finish` can complete independently eligible selected
Docker teardown but holds source, Git, generated state and the original recovery record. Do not move a
pending checkout or its recovery state to another host or replace its recorded pair to clear a hold.

On Linux, host removal needs GNU `find` and `mv` (with `--no-copy`), `getfacl` (`acl`), `lsattr` (`e2fsprogs`),
and `lsof`. Use a host context that can inspect live processes through procfs and a filesystem
that reports ACLs and flags. Nested mounts, including same-device binds, and any active or unqualified host
reader hold removal. If a check is unavailable, keep source, Git and the remaining configuration and recovery
file. Restore the missing tool or qualified visibility, then retry the same finish. Do not bypass the check or
change the recorded pair. Separately eligible Docker retirement can already have completed.

If a stock `down --retire` is pending, complete that Docker-only command before running `finish`. If `finish`
was interrupted during Docker removal, rerun the original `finish` command on the same Docker endpoint instead.
It checks the original publication again and resumes only the exact remaining Docker resources. Do not switch
commands, edit the receipt or repin the runtime. Both commands use complete native Docker inventories;
unavailable inventory is an error. Preserve the locator until source retirement.
Do not delete source with raw Git/rm, force Worktrunk or bypass its hooks.

After required independent acceptance, exact publication verification and durable outcome recording, run from
the canonical safe checkout:

```sh
./bin/runtime finish --worktree /absolute/registered/path   --outcome /absolute/surviving/outcome.md --published-oid FULL_OID   --pr https://github.com/OWNER/REPOSITORY/pull/NUMBER
```

The outcome must survive outside disposable source and runtime. A stale finish cannot retire a changed checkout.
Separately authorized Docker-only down is still available. Once the finish subject qualifies, Docker retirement
can proceed even if dirty source, an active reader or filesystem protections hold source removal.
Keep the Docker and host checks separate. Recheck generated paths after Git removal and before deleting them,
including the exact surviving locator. Do not treat its shared parent as disposable.
All ignored files inside the delivered task checkout are disposable, including dependency installs and
build output. Save anything needed for delivery in the PR or surviving outcome outside both source and runtime before
running finish. It rechecks effective pre/post-remove hooks in both canonical and target contexts. The exact
hook in `.config/wt.toml` calls plain canonical `down` as a final runtime check; it does not request retirement.
Only absent hooks or the exact repository hook are admitted. Unknown, user or changed hooks retain source
without suppressing Docker down. Per-invocation consent never persists trust or skips a hook.

**During rollout, verify the tooling in canonical main before running `finish`.** Check that its actual
`bin/runtime` and guarded remover support both layouts, pin and verify the original retirement revision,
and use non-force Worktrunk removal. Both canonical `bin/runtime finish` and the canonical `bin/down`
that the hook calls must support the selected layout and the `checkout_binding` locator field. Support
for both layouts alone is not enough. Updating the task checkout does not update the wrappers in canonical
main. If canonical tooling is old or cannot be verified, hold source, the local ref and generated state
until the canonical checkout adopts the supported tooling through normal delivery.
Under existing retirement authority and proof, run `./bin/down --worktree "$PWD" --retire` **from the updated
registered task checkout** for Docker-only teardown. This does not authorize a subsequent old `finish`.
Do not patch or restart active main to clear the hold.

For TASKs that explicitly adopt [prospective acceptance and closeout](../../planning/CONVENTIONS.md#prospective-acceptance-and-closeout),
Land must verify required delivery proof before invoking `finish`. Ready state and the published head alone
are not sufficient. On the general path, an open PR qualifies once it is ready for review and its exact head
is published, subject to the TASK's proof requirements; pending merge-only checks do not block cleanup.
A verified merged PR can qualify under the existing cleanup-only rules.
Finish removes the checkout with Worktrunk's ordinary clean-source check. It deletes an eligible local ref
or reports `retained_unmerged` for the unchanged local ref; it never force-deletes the branch or changes the
remote PR branch. Verify source, registration, local ref outcome, Docker resources and generated state separately.
Finish records the exact qualified commit in the locator, separately from the live runtime's original
revision, before Docker retirement or Git removal. If interrupted after Git removal, use the original
absolute path and surviving locator to resume.

```text
Pin commit  ->  remove Git source  ->  clear generated files  ->  move locator next to runtime directory
            ->  remove empty runtime directory  ->  remove locator last
```

`runtime inspect` reports either locator location during recovery. Rerun with the original commit and the same
durable outcome and publication proof, never a surviving ref as selector. If the locator lacks the original
revision or the requested revision differs, stop and retain state. An older locator without a revision still
works while Git source is present and can prove the exact checkout. A local fixture without a publication
callback must also reprove that the original commit is in canonical history. If native
resources reappear after source removal, finish holds them for separate teardown qualification. After retirement,
repeating the exact path, including a non-default path, only checks for absence when no locator remains. Existing unregistered source, unexplained
state or native resources hold; an already-absent result does not verify a ref or a publication.

## Local QA and shared HTTPS

The QA agent runs required browser and terminal checks and collects the evidence, even when a command is called
manual. Use only the selected, authorized checkout and controlled test data. Prefer existing DNS and trust with
prepared fixtures; if setup requires a change to shared settings or new access, keep approval with its owner
and report the affected check under [QA ownership](../../planning/CONVENTIONS.md#qa-ownership-and-unavailable-evidence).
A voluntary preview is not a verification handoff.

Prepare dependencies and start the exact isolated checkout using the commands above. For a browser smoke
check, use the loopback URL reported by `./bin/runtime docker compose ps`. To preview the same running
checkout through shared HTTPS, run from that checkout with an absolute path to a Fight Agent OS supplier
checkout that supports framework previews.

```sh
./bin/ingress certificate --certificate-action setup --supplier "$supplier"
./bin/ingress preview --supplier "$supplier"
```

Operate the shared supplier separately. In Herd mode, render the owned include after certificate setup
and before preview. For a single framework, use `./bin/ingress herd-config --supplier "$supplier"`.
For multiple frameworks, render all consumers together using the supplier's documented command.
Inspect, install, syntax-check and reload the owned Herd include explicitly. See
`docs/engineering/RESOURCE_LIFECYCLE.md` in Fight Agent OS for details.

The framework owns its HTTP service and readiness. Stop this checkout and its gateway together using
`./bin/down --worktree "$PWD"`. Remove its preview leaf explicitly with
`./bin/ingress certificate --certificate-action remove --supplier "$supplier"` after teardown.

## Private browser tools

Mailpit is available for main and each enrolled worktree. Horizon is available for main only. Use a trusted
loopback HTTPS front door and a Fight supplier whose running route generator supports both the
[Mailpit inbox](https://github.com/johnnickell/fight-agent-os/blob/090ac321a438ef77fda1ed5580a36aabafe24824/docs/engineering/LOCAL_INGRESS.md#mailpit-inboxes)
and [named tool](https://github.com/johnnickell/fight-agent-os/blob/090ac321a438ef77fda1ed5580a36aabafe24824/docs/engineering/LOCAL_INGRESS.md#named-browser-tools)
contracts. The supplier owner adopts that version separately. The front-door owner must enable exact TLS
passthrough in external mode, or qualify and reload the scoped Herd include in Herd mode; never expose tools
on a public listener. Verify that the approved names resolve locally and use a valid project base/wildcard
leaf and existing workstation trust. If the system OpenSSL lacks hostname verification, set
`FIGHT_INGRESS_OPENSSL` to the absolute path of an already-installed compatible executable as described
in the supplier runbook. `bin/up` does not prepare the supplier, certificates, DNS or trust.

1. Stop only the selected checkout's current TLS gateway before changing a saved choice. Use the exact
   `https` or `fight-https-preview` container ID from `./bin/runtime docker ps --no-trunc` inside that
   checkout. Recheck the Compose project and checkout label before `docker stop ID`. Do not stop the
   supplier, Mailpit, or peer gateways.
2. From the supplier, preview the inbox choice:
   `./bin/local-domain plan --project-root /absolute/canonical/app --worktree /exact/checkout --task TASK-NNNNN --mailpit on`.
   For main replace `--worktree … --task …` with `--primary`. For main Horizon, use a separate fresh
   `--primary --tool horizon --tool-state on` plan with the same project root. Review the exact checkout,
   old and new choices and returned `mailpit_url` or `tool_url`, then apply the printed plan path. Main
   must contain the Laravel version declaring `horizon`; do not add peer or worktree Horizon choices.
3. Copy those **exact** approved URLs into `$inbox` and `$horizon`. From the Laravel checkout, explicitly
   offer only the tool(s) wanted for this startup:

   ```sh
   ./bin/up --mailpit-inbox "$inbox" --horizon-ui "$horizon" # main, one or both options
   ./bin/up --worktree "$PWD" --task TASK-NNNNN --mailpit-inbox "$inbox" # worktree, use actual TASK
   ```

   The offer replaces the app-only preview for this startup; it does not start a second project. It
   removes the ordinary app port mapping and sets the enrolled app origin on the running Laravel services.
   No tool port is published. Startup checks the app root, Mailpit `/readyz` and Horizon `/horizon` for
   requested hosts through normal DNS and curl trust. For QA, the QA agent opens the exact tool URLs in a
   normally trusted browser and records whether the UI loads. Inspect only synthetic mail; never copy capture
   contents or links into evidence.
   The supplier's aggregate status can fail at the app's `/api/v1/auth/csrf`, which belongs to TASK-00019;
   use the scoped startup checks and browser for this slice, not insecure curl or a host port.
4. Ordinary `bin/up` with the same checkout selector and no tool flags withdraws all tool offers and restores
   the normal app-only preview (and ordinary app port). Saved choices survive restart and down. To clear a
   choice, stop the exact TLS gateway and preview/apply `--mailpit off` or `--tool-state off` separately,
   then restart with only the remaining wanted offers. Follow the supplier runbook for Herd retirement and
   [local tooling retirement](#retire-docker-before-source) for the app; don't remove shared leaves or trust.

### Tool request boundary

```mermaid
flowchart LR
    Operator[Local operator] -->|Save exact checkout choice| Supplier[Shared HTTPS supplier]
    Operator -->|Offer exact URL for this startup| Gateway[Laravel https gateway]
    Browser[Trusted local browser] -->|Loopback HTTPS| Supplier
    Supplier -->|Verify TLS and exact Host and SNI| Gateway
    Gateway -->|App only or main Horizon over FastCGI| PHP[Checkout Laravel FPM]
    Gateway -->|Inbox host only over private HTTP| Mailpit[Checkout Mailpit]
    PHP -->|Gateway admission then Horizon| Redis[Checkout Redis]
```

The [managed browser-tool adapter](../../scripts/native-browser-tools.php) uses the supplier's exact-checkout
lookup to check the binding and granted names. It renders only the offered names and mounts the existing
leaf/key on `https`. The supplier admits each
tool using both the saved choice and running offer. Only `https` joins both networks. The
[gateway configuration](../../etc/docker/https/nginx.conf) rejects unknown TLS names and checks raw Host, SNI
and origin-form at each [exact virtual server](../../etc/docker/https/server.conf.tmpl). Tool requests with a
foreign Origin are denied; unsafe methods require the same Origin. [Mailpit](../../etc/docker/https/mailpit.inc)
uses a fixed private HTTP upstream and same-origin WebSocket for inbox updates. The
[Horizon virtual server](../../etc/docker/https/horizon.inc) serves only the dashboard prefix and sets a private
FastCGI parameter, not a forwarded header. [Laravel admission](../../app/Adapter/Http/Middleware/Web/LocalHorizonAdmission.php)
requires that parameter on local HTTPS; Horizon uses Laravel's web middleware with host-only session cookies.
No app-host, production, default or peer fallback grants access. The gateway does not log request URLs.

## Maintainer ownership

### Shared PHP rollout boundary

[Agent OS TASK-00772](https://github.com/johnnickell/fight-agent-os/blob/develop/planning/tasks/00772-TASK.md)
owns the managed host launcher, private host PHP, release selection and immutable CI setup. Laravel continues to
own the decisions below. Keep the existing wrapper arguments and exit behavior.

| Wrappers | Laravel keeps |
| --- | --- |
| `bin/runtime`, `bin/up`, `bin/down`, `bin/exec` | Compose configuration, ownership labels, readiness, protected paths, data retention and exact publication and hook checks. |
| `bin/ingress` | Laravel's allowed routes and tool offers, with explicit certificate and route changes. |
| `bin/build` | Ordered Laravel checks, application PHP, client build, build inputs and reuse rules. |
| `bin/planning-check`, `bin/archive-planning` | Offline read-only checks, explicit view refresh, archive preview and exact record selection. |

The maintainer approved the shared [pilot candidate](../../planning/tasks/00040-TASK.md#decisions-and-coordination)
for local qualification. Follow the supplier's verified kit instructions; Laravel does not install or pin host PHP
locally. Check the exact installed pair and capabilities before taking effects. Report the supplier's restore or
setup action if a required capability is missing. For interrupted retirement, keep the original absolute checkout,
revision, locator and recorded provider and CLI identities. Restore the recorded pair to resume; do not change
its identity to the active default. Application PHP stays separate.

After installing the approved kit, use the normal planning commands:

```sh
./bin/planning-check
./bin/archive-planning tasks TASK-00037  # Preview only
```

The launcher checks API 1 and `planning` (plus `archive` for the archive command), resolves the active pair
once and runs that exact pair. To exercise an already selected pair, set `FIGHT_TOOLING_PAIR` to the digest
from `fight-tooling discover`. Set `FIGHT_TOOLING_LAUNCHER` only if the approved launcher is installed in a
different private store. These commands work offline without system PHP, Python or Docker. Missing tooling
holds the command until the supplier launcher or exact pair is restored. Review a preview before any authorized
`--apply`; qualification applies belong in disposable copies.

### Select verification

Run `./bin/build` from the selected checkout. With an API 1 kit that offers `verification-selection`, the
command compares against `refs/remotes/origin/develop` by default, including staged, unstaged and untracked
changes. For a different PR target, set `FIGHT_VERIFY_BASE` to its known target ref or exact commit. A
confirmed planning-only change runs offline `./bin/planning-check` and Git whitespace checks without
application setup. The logs say the application gate was unaffected, not that it passed. Policies, scripts,
workflow configuration and other non-record inputs still select the application gate. An ordinary runtime
pin selects the exact recorded tooling pair; planning stays lean if that pair supports the selector and the
comparison qualifies. An empty or uncertain comparison, a missing selector capability or an interrupted
application build uses the application path. Pending retirement or unverified recovery state holds the build.
An older kit without `verification-selection` cannot qualify a planning-only run.

`./bin/build --full` selects both planning and the application gate, preserving eligible cache reuse.
`./bin/build --force` also bypasses reusable application evidence. CI checks out the exact PR head and compares
it to the PR base with full history, not to the previous PR commit. For pushes it uses the recorded before/after
range, or selects all checks if it cannot prove ancestry. An administrative B on an implementation PR still has
the implementation diff against the target. Verify the required hosted gate separately on A and B.

When an approved kit exposes the selector, qualify it in an unbound disposable checkout. Use a known
comparison commit and change only an eligible TASK's priority, refreshing generated Markdown as needed.
Run `FIGHT_VERIFY_BASE=<comparison> ./bin/build`; require planning and whitespace success, application
reported unaffected, and no Docker, dependency, database or ingress effects. An invalid TASK edit and,
separately, trailing whitespace must fail the selected gate. Restore the valid planning edit, then add a
maintained source change and confirm the application gate is selected. Repeat with committed changes against
the same comparison, including a planning-only last commit on an implementation branch.

### Application gate and recovery

The application gate uses managed host PHP and the shared phase runner (API 1,
`planning`, `build`, `build-workflow`, `runtime`, `runtime-workflow`). No system PHP or Python is needed on the
host; the preparation and application gate still use Docker and application PHP. CI runs the same command
after verifying the supplier kit. The schema 9 cache checks and receipt locations are unchanged: compatible
managed receipts are still eligible if every input, artifact and original evidence check matches.

On a miss, the build records its physical checkout and registration, branch, revision, Compose project
and exact tooling pair before
dependency or Docker effects. Preparation stops after 1,800 seconds; a timeout does not start the application
gate. If the build fails or is interrupted, rerun `./bin/build` from the same checkout. The build uses the
recorded pair even if another pair is active or there is no default. Restore a missing pair from the supplier's
verified kit. A conflicting build and runtime pin holds the build rather than changing either record. An interrupted
build is still tied to its exact recorded HEAD, even if the live runtime admits a later commit. Resume the
build before starting retirement.

An unreadable or malformed build pointer stops the command, even with `--force`: it may be the only reference
to a pending build. A missing, unreadable or invalid pending receipt also stops the build. Keep the state and
recover the original record or restore read access before retrying; don't delete the pointer or fall back to a
different pair. A recognizable success pointer still falls back to a full gate when its application evidence no
longer qualifies. A cache hit runs planning freshly and reuses only a qualifying application receipt from the
same tooling identity.

Use the managed host CLI for image naming, Docker forwarding, inspection, one-off execution, startup,
standalone ingress, ordinary shutdown and explicit Docker-only retirement. Image naming and `docker ps` check the selection without
creating a locator. For a fresh isolated registration:

```sh
./bin/runtime inspect --worktree "$PWD"
./bin/up --worktree "$PWD"
./bin/exec php --version
./bin/down --worktree "$PWD"
```

Run these from that registration. Laravel checks API 1 `runtime,runtime-workflow`, verifies Git and Docker
ownership, and reads compatible older locators without edits or repinning. New isolated locators and
eligible finish operations can add `checkout_binding` to record the physical checkout and Git registration.
Docker-only retirement can also add or refresh this field as described below. Older wrappers may reject
locators containing it. Startup, first inspection and one-off execution can record the provider, CLI, branch
and revision for a new isolated runtime. Ordinary inspection does not
pin an already-owned unpinned locator, even if the checkout has no Docker resources. Existing unpinned
stacks and main keep their unpinned records; ordinary build and `docker compose` forwarding do not create
a fixed-revision pin. A missing active default allows resuming a verified pin or using an explicitly selected
installed pair.

Ordinary `down` uses the native inventory and exact container and network IDs, not the source Compose file.
It does not remove volumes or images. A foreign or stopped consumer holds the affected operation, and a
managed runtime that reappears after source removal holds for recovery. For ingress, Laravel checks
`ingress,ingress-workflow` and the exact canonical
supplier checkout. The supplier owns certificates and routes; Laravel keeps Compose, readiness and browser-tool
checks. Application PHP remains in the container.

After the initial pin, these commands use the recorded pair even without an active default. You can make
ordinary commits, merge the delivery base, and commit planning closeout on the same branch without
rewriting the locator or recreating resources. The wrapper verifies the physical checkout, Git registration,
and forward history. For older locators it verifies that the checkout and registration predate the locator.
The file-backed Git logs for the registered worktree's HEAD and the recorded branch must reach the time
recorded in `checkout_binding` (or locator creation for older locators without a binding) without gaps.
The branch log distinguishes advances on that branch from temporary checkouts.
Commands refuse access on a different branch; switching back to the original branch and its unchanged or
forward tip restores access when the logs prove that history. A replacement checkout, a rewind or divergence
of the recorded branch, or missing evidence still holds the runtime. Leave the runtime in place when Git
cannot prove ownership. Do not edit the locator or expire either log to clear a hold.

For an interrupted build or retirement, restore the operation's original branch, exact revision and
checkout, not just a descendant. Restore the recorded tooling pair with the supplier's verified kit if it
is unavailable, and use the original command. Do not mix old wrappers with this runtime. Ordinary `down`
keeps named data.

With explicit retirement authority, run `./bin/down --worktree /absolute/registered/path --retire`. It removes
only qualified project containers, networks, local named volumes and checkout-labeled image tags. It leaves
source, Git registration, generated configuration, anonymous volumes and custom volume devices alone. A custom
device, an unknown project volume or a foreign consumer (even stopped) holds retirement. A name alone is not
proof of ownership. Do not race this operation with direct Docker or filesystem changes to its targets.

Before removing anything, the command records the exact tooling pair, checkout identity, Docker daemon and
admitted resources in the existing locator. If interrupted, run the same explicit retirement against the same
checkout and Docker endpoint. It reconciles resources that are already gone, refuses new or changed targets,
and clears the pending record only after verified absence. When Docker-only retirement clears that record
from a locator with runtime ownership (`identity`), it adds or refreshes `checkout_binding` with the physical
checkout and Git registration, the retirement commit and the completion time. Future live history checks use
that commit and time as their new starting point. The locator stays in place and any existing tooling pin,
including its recorded pair and revision, stays unchanged. If project resources are already absent and no
retirement is pending, the command reports `Runtime already absent` and leaves the locator untouched.
Do not edit the locator, use ordinary down to resume, or use older wrapper code to complete a pending operation.

Managed `runtime finish` also requires `retirement,consumer-recheck,configured-mounts,protected-files` on the
recorded pair. A missing capability holds source and generated state after any separately safe Docker effects;
install a compatible supplier pair for new operations, never rewrite an existing pin. Stock `finish` uses the
managed guard even on a never-started checkout. Once pinned, resume with the original absolute path, revision
and outcome, even if only `<project>.retiring.json` remains. An older finish receipt without its managed pair
or original revision is held rather than adopted. After the
runtime directory is gone, the guard checks that exact file again, not the shared runtime parent. The source
hold includes unknown host readers and does not inspect processes inside peer containers.

### Hosted tooling setup

CI reads the operator-managed Actions variable `FIGHT_TOOLING_KIT`. Set it from the single approved Agent OS
release selection used by the starters: a JSON object with `tag`, full `commit` and `manifest_sha256` (the
published digest of `VERIFY-SHA256SUMS`). This is public configuration, not a secret. Update the variable when
the supplier changes the approved kit; do not commit a Laravel release pin or use `latest`. Keep the same
selection for both required hosted proofs for this TASK.

The [Build workflow](../../.github/workflows/build.yml) uses the pinned Agent OS `setup-fight-tooling` action.
It verifies the exact checked-out commit, the immutable public kit and its Linux x86-64 pair, and exposes only
the verified private launcher to the gate. It does not activate a default or persist checkout credentials.
The first attempt saves `fight-tooling-selection-build` before installation. A retry restores this run's saved
selection and never resolves the Actions variable again. If the original checkpoint is missing, the retry must
hold; investigate before an operator authorizes a new run. The `fight-tooling-identity-build-<attempt>` artifact
records the safe selection, exact subject, provider and CLI identities and capabilities, and runner image and
architecture. A local container run is not hosted proof. Keep the required `build` job name unchanged.

`etc/local-tooling.json` binds local runtime setup, the gate and artifact paths. Update it whenever those
contracts change. The managed PHP adapters in `scripts/` own Laravel policy and call the installed shared
provider. The [pre-cutover Python adapters](https://github.com/johnnickell/project-laravel/tree/acd061547c63c8c43d3941a5bdef7132b086ae93/scripts/local_tooling)
are historical. Their guarded native removal modules were originally adopted from
[Agent OS at `cbdf915`](https://github.com/johnnickell/fight-agent-os/tree/cbdf91562b2a5a8afb1c67cb83f24891f52015c5/scripts/resource_lifecycle).
Their removal does not change supported locator or receipt formats. Validate these tools directly with native
Compose/Worktrunk and normal gates, outside product test suites.

The production-runtime probe uses a separate project-scoped `runtime` image; it does not retag the running Compose `api` image.

Local development builds set native `BUILDX_NO_DEFAULT_ATTESTATIONS=1` for the build command so cached executable layers retain a stable immutable image identity instead of a timestamped attestation index. Release/publication commands retain their own policy. This does not permit publishing local images.

Use `./bin/runtime docker ps` to list all selected-checkout containers and their published ports, including plain-run tool previews. `docker compose ps` lists Compose services only.

## Automatic local domain registration

Fight owns registry state, binding selection and route grants. Laravel launchers use the configured supplier's
commands, not its registry files, full status inventory, version checks or hostname formulas. Laravel still owns
checkout selection, its Compose runtime and its local teardown guards. [TASK-00042](https://github.com/johnnickell/project-laravel/blob/1f0534e7b0f3effc770ea5e0f97b7cd9c51dd2ca/planning/tasks/00042-TASK.md)
tracks the pending v3 handoff, gateway and retirement changes; the steps below describe the current launcher.

Configure discovery once with that supplier's `bin/local-domain install`, or set
`FIGHT_INGRESS_SUPPLIER` to its absolute checkout path for one invocation. Discovery
uses `fight/local-ingress.json` beneath `XDG_CONFIG_HOME` (default `~/.config`), never
a private author path. DockerProxy is optional; the standard supplier supports its
own loopback front door and scoped DNS. Unenrolled projects retain ordinary startup.

Enroll this app's chosen `local.{domain}` explicitly using the supplier's
`bin/local-domain plan --project-root /absolute/canonical/app --namespace local.example.com
--primary`, then apply the printed plan. `local.example.com` is illustrative; this
starter does not choose a public domain for its users. DNS, trust and project leaf
preparation remain separate explicit operator operations.

Once enrolled, `bin/up --worktree /exact/path --task TASK-NNNNN` updates the shared
local registry, including build-only preparation. Existing bindings remain stable;
new worktrees may infer a TASK only from `feature/task-NNNNN-*` and its actual record.
Normal startup passes the registered binding to the supplier's `preview --expect-binding`. Main uses its
explicitly assigned base name. Optional browser tools need `local-domain lookup` for the exact registered
checkout; Laravel does not read the registry or infer tool names. Use a maintained supplier that supports
the registry already in use and these commands. Prepare its CLI explicitly (`sh scripts/runtime-php --version`
from that checkout); Laravel runs it in prepared-only mode. Missing supplier, certificate, grant or route
prerequisites fail clearly. No fallback origin, silent CA enrollment,
shared service restart or database import occurs.

`bin/ingress` can use the same discovery pointer when `--supplier` is omitted.
The supplier's local-domain preview/remove operation retires bindings explicitly
before source retirement; `bin/down` stops runtime but retains names for restart.
Project leaves cover the base and one-level wildcard; use explicit certificate
`renew`/`restore` and refresh affected gateways, preserving the shared CA.

This adapter rollout was authorized with Fight Agent OS TASK-00589 on 2026-11-10.
Only local tooling changes; no framework product capability or dependency upgrade.
Validate with native commands and this repository's full gate. Independent acceptance,
publication and live installation remain separate from implementation.
