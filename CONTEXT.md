# Project context

Fight Laravel Starter is a public-source, Laravel-native application consumer of Composer packages Fight Common
and Fight AccessControl. It is not their implementation home or a framework-support certification profile.
Laravel owns providers, routing, HTTP, security integration, persistence, queues, presentation, and operations.
Package Domain/Application behavior remains upstream-owned.

The lock selects the published Common `v2.2.0` and AccessControl `v0.14.0` artifacts with Laravel `v13.45.0`
and Symfony HttpFoundation/HttpKernel `v8.1.13`. [TASK-00050](planning/tasks/archive/00050-TASK.md) records the Common
upgrade and shared form validation. [TASK-00043](planning/tasks/archive/00043-TASK.md) records the prior paired adoption,
bootstrap cutover and recovery guidance. [TASK-00041](planning/tasks/archive/00041-TASK.md) updates the
container baseline to PHP 8.5.14 without changing the lock. The [prior 1.4/0.8 handoff](planning/wayfinder/fight-package-baseline-1.4-0.8.md)
describes the earlier baseline, not the current lock.

The application serves the HTML homepage and retains the Laravel default transaction connection and fail-closed
JWT/HMAC credential selection. HTTP and trusted in-process callers admit list and revoke separately before
calling the configured Fight Common buses. Package handlers use [Laravel Eloquent repositories](docs/engineering/ADMIN_SESSION_PERSISTENCE.md)
on PostgreSQL. List reads the owner-scoped page; revoke checks the session owner at entry and commits the
conditional update with restricted audit before the configured dispatcher publishes success. [TICKET-00009](planning/tickets/archive/00009-TICKET.md) records the persistence and atomic
audit proof, including the opt-in checkout-private test database. The two serving admin session routes use verified
bearer identity and fresh permission admission before protected inputs. [TICKET-00010](planning/tickets/archive/00010-TICKET.md)
records the Kernel proof. These admin routes do not issue tokens. Persistent HMAC replay prevention remains out of scope.

[TASK-00043](planning/tasks/archive/00043-TASK.md) adds [atomic Super Admin bootstrap](docs/engineering/FIRST_ADMIN_INVITATION.md)
through native Artisan. PostgreSQL commits the pending User, both Role memberships, the marked invitation and
permanent installation evidence together. A reference-only Redis wakeup starts Horizon delivery after commit.
The operator recovers the original User and exact invitation generation. Minute cron discovers due work and expiry.
[Private HTTPS tools](docs/engineering/LOCAL_TOOLING.md#private-browser-tools)
use checkout-specific grants for Mailpit and Horizon on main and worktrees. Agent OS activates and verifies granted
routes; Laravel keeps the tool backends private and Horizon off the application host. [TASK-00019](planning/tasks/archive/00019-TASK.md) adds explicit browser
redemption, login, cookie-backed restoration, live principal admission and logout through the
[branded workspace](docs/engineering/ACCOUNT_WORKSPACE.md). Recovery, personal session administration and
private API documentation remain separate slices.

[TASK-00055](planning/tasks/00055-TASK.md#completion-notes) qualifies ordinary invitation issuance via
[`POST /api/v1/invitations`](docs/api/invitations.openapi.yaml). Laravel checks live `INVITE_USERS` before
validating the email; AccessControl coordinates a pending User with only `ROLE_USER`, the grant, durable delivery
and required audit. A recorded invitation does not confirm delivery or activation; inspection and retry are not
part of this endpoint.

Support receipts, lowest/latest certification lanes, complete-provider inventories, and upstream-only/meta-tests
are retired. Product tests cover the homepage, application credential selection and rejection, transactions on
the SQLite test connection, and the shared HTTP and non-HTTP session boundary. Exact coverage still includes all of `app/`;
combined coverage is not Unit-only, PostgreSQL, or durable-delivery evidence.

`./bin/build` is the local and hosted gate, without certification. A verified planning-only comparison can
run just offline planning and whitespace checks. Use `./bin/build --full` when you want application setup and
verification regardless of the comparison. Start the assigned runtime through Agent OS before local application
verification. Each selected application pass runs quality tools and tests, compiles the frontend and verifies
production boot. Docker layers and dependencies are reusable; application results are not. The retired plans
for the [shared PHP gate](https://github.com/johnnickell/project-laravel/blob/1f0534e7b0f3effc770ea5e0f97b7cd9c51dd2ca/planning/tasks/00028-TASK.md)
and [running-Compose wrapper](https://github.com/johnnickell/project-laravel/blob/1f0534e7b0f3effc770ea5e0f97b7cd9c51dd2ca/planning/tasks/00029-TASK.md)
are historical, not current gate instructions.
Receipts and prior success claims in migrated TASK records are historical only.
All live planning now uses EPIC → TICKET → TASK; `planning/MIGRATION.md` traces the converted identities.

EPIC-00001's 2026-10-24 amendment approves broad Agent OS adoption with narrow Laravel exceptions. TASK-00006's
current-package upgrade is delivered and merged through PR #13 at `3fa576d`; its owning completion notes retain
review/QA acceptance and hosted-delivery provenance. Integrated TASK-00007 supplies standalone-bug planning support
and patched container baselines, without implementing the successor gate.

Historical delivery-tooling checkpoint: the mechanism described in the next paragraph is retired under the
current [publication-closeout contract](planning/CONVENTIONS.md#publication-closeout). Preserve its acceptance/
publication evidence, not its former active queue or reconciliation duties. Land now closes accepted TASK/current
docs, validates the exact live own PR and retires eligible owned local resources during delivery; human merge
remains separate without recurring post-merge planning work.

TASK-00008 delivered bounded planning synchronization through PR #15, merged at `54a071d`:
generated Board/Roadmap current TASK summaries, explicit
`delivery: awaiting-merge` markers, and `./bin/planning-check --check-delivery` for read-only live handoff checks.
The build's fail-fast planning check remains offline. TASK-00012 implements Fight Common's corrected read-only
resolution of exact merged/integrated done publication snapshots and explicit, evidence-preserving
`--reconcile-delivery` at authorized Work/Land/substantive planning intake. Its implementation is independently
accepted with behavioral QA PASS; the TASK's completion checkpoint preserves candidate/report provenance.
That historical checkpoint tracked publication in the former Board delivery section and PR body; the current contract uses the actual PR and ignored delivery evidence.
Normal human merge no longer requires a routine cleanup request. Closed-unmerged, uncertain or unintegrated
handoffs remain blocking. Local [delivery pre-submit](planning/CONVENTIONS.md#delivery-pre-submit-and-final-handoff)
requires Land to reconcile affected authored handoffs as well as generated views; human merge remains separate.
These safeguards do not complete broader workflow adoption or change acceptance/hosted-proof requirements.
The approved adoption requirements split is recorded in
[TICKET-00013](planning/tickets/archive/00013-TICKET.md) (workflow/evidence binding) and
[TICKET-00014](planning/tickets/archive/00014-TICKET.md) (prospective closeout). Their concrete conventions are accepted;
TICKET-00013's complete plan is approved in [TASK-00009](planning/tasks/archive/00009-TASK.md) (naming migration) and
[TASK-00010](planning/tasks/archive/00010-TASK.md) (workflow/report binding, dependent on TASK-00009). TICKET-00014's complete
single-TASK plan is approved as [TASK-00011](planning/tasks/archive/00011-TASK.md), with no TASK blockers. The selected
adoption slice has complete accepted TASK plans; the Board owns execution. TASK-00009 delivered the
maintainer's coherent Agent OS naming migration: `TICKET-NNNNN` identities with unchanged numeric
`NNNNN-TICKET.md` filenames, relationships and classified historical provenance. It also delivered the approved
local default-Build recommendation for new implementation and confirmed defects, with Work reserved for explicit
implementation-alone requests. Independent Review accepted A, applicable QA passed, and required hosted proof
is recorded; PR #18 merged into develop at `8b372b3` and its published head/merge/local-integration evidence is
retained in TASK-00009's delivery reconciliation. Its ended marker is retired. The
[Laravel workflow binding](planning/agents/workflow-binding.md) delivered by TASK-00010 maps shared workflows
and evidence to this repository and completes TICKET-00013. The owning TASK records acceptance.
[TASK-00011](planning/tasks/archive/00011-TASK.md) completes TICKET-00014's separate
[prospective closeout policy](planning/CONVENTIONS.md#prospective-acceptance-and-closeout) for explicit TASK
adopters. The owning TASK records acceptance separately from delivery; the broader API/SPA scope remains
unimplemented by this slice.
The [Agent OS project command](docs/engineering/LOCAL_TOOLING.md) owns new lifecycle assignments. Existing
operations retain their original installations and evidence; no global installation is implied.
