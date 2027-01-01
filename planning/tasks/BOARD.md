# TASK Board

## Routing index

Read only current human decisions and active work below; otherwise the first ready TASK.
Use [lightweight routing](../CONVENTIONS.md#lightweight-work-routing) for validation and evidence limits.
[Wayfinder status and frontiers](../wayfinder/README.md) answer the decision-routing question.
Use the [Roadmap](../ROADMAP.md) and current handoffs for planning phases; do not infer full decomposition from closed maps.
Read the referenced current section, not the full historical record. Missing handoff/phase needs owner input.

Record metadata owns status, hierarchy, dependencies and priority. This is the sole execution frontier;
marked sections are generated offline by `./bin/planning-check --write`. Land validates its exact live subject
under [publication closeout](../CONVENTIONS.md#publication-closeout), not a persistent delivery queue.

## "What's Next?" Contract

Return the current human decision under **Now** and any **Active Work** TASK; otherwise return the first
executable TASK under **Ready Frontier**. If none exists, say so and point to the planning decision. Never
substitute a requirements TICKET for an approved implementation TASK.

## Now

Use the ready frontier below for the next implementation TASK.
See the [release plan](../ROADMAP.md#current-release-priority) and [earlier decisions](https://github.com/johnnickell/project-laravel/blob/1f0534e7b0f3effc770ea5e0f97b7cd9c51dd2ca/planning/tasks/BOARD.md).

<!-- planning:next -->
| Route | TASK | Title | Status | Readiness |
| --- | --- | --- | --- | --- |
| Ready Frontier | [TASK-00054](00054-TASK.md) | Align Artisan bootstrap recovery with the shared invitation command | ready-for-agent | — |
<!-- /planning:next -->

## Wayfinder Review

No active Wayfinder decision. [Complete Laravel AccessControl API and SPA](../wayfinder/complete-access-control-api-and-spa-map.md)
is closed. [WF-009](../wayfinder/tickets/WF-009-capability-spine-handoff.md) hands the scope to
[EPIC-00001](../epics/00001-EPIC.md). Use the ready frontier above for current implementation routing.

<!-- planning:tasks -->
## Active Work

No TASKs.

## Ready Frontier

| Order | TASK | Title | Parent TICKET | Status | Blocked by / readiness | PR |
| --- | --- | --- | --- | --- | --- | --- |
| 2 | [TASK-00054](00054-TASK.md) | Align Artisan bootstrap recovery with the shared invitation command | — | ready-for-agent | — | — |

## Waiting

No TASKs.

## Needs Info

No TASKs.

## Human Action

No TASKs.

## Needs Triage

No TASKs.

## Recently Done

| Order | TASK | Title | Parent TICKET | Status | Blocked by / readiness | PR |
| --- | --- | --- | --- | --- | --- | --- |
| 1 | [TASK-00001](00001-TASK.md) | Adopt Released Fight Packages and Retire Certification | [TICKET-00006](../tickets/00006-TICKET.md) | done | — | https://github.com/johnnickell/project-laravel/pull/10 |
| 1 | [TASK-00006](00006-TASK.md) | Upgrade Fight Common to 1.4 and AccessControl to 0.8 | [TICKET-00012](../tickets/00012-TICKET.md) | done | [TASK-00001](00001-TASK.md) | https://github.com/johnnickell/project-laravel/pull/13 |
| 1 | [TASK-00007](00007-TASK.md) | Refresh vulnerable PHP, Node and NGINX container baselines | — | done | — | https://github.com/johnnickell/project-laravel/pull/14 |
| 1 | [TASK-00008](00008-TASK.md) | Keep planning routing and delivery handoffs synchronized | — | done | — | https://github.com/johnnickell/project-laravel/pull/15 |
| 1 | [TASK-00009](00009-TASK.md) | Adopt Agent OS Planning Identities | [TICKET-00013](../tickets/00013-TICKET.md) | done | — | https://github.com/johnnickell/project-laravel/pull/18 |
| 1 | [TASK-00012](00012-TASK.md) | Resolve Integrated Delivery Handoffs Without Cleanup Requests | — | done | — | https://github.com/johnnickell/project-laravel/pull/19 |
| 1 | [TASK-00026](00026-TASK.md) | Repair Laravel formatting and architecture checks for owned PHP | — | done | — | https://github.com/johnnickell/project-laravel/pull/41 |
| 1 | [TASK-00033](00033-TASK.md) | Prevent the main Laravel API mount from holding isolated cleanup | — | done | — | https://github.com/johnnickell/project-laravel/pull/54 |
| 1 | [TASK-00037](00037-TASK.md) | Prevent uncertain bind resolution from authorizing Laravel cleanup | — | wontfix | — | — |
| 1 | [TASK-00040](00040-TASK.md) | Fix Laravel bind retirement with the shared PHP tools | — | done | — | https://github.com/johnnickell/project-laravel/pull/72 |
| 1 | [TASK-00041](00041-TASK.md) | Replace outdated Laravel CLI and FPM images with PHP 8.5.14 | — | done | — | https://github.com/johnnickell/project-laravel/pull/66 |
| 1 | [TASK-00044](00044-TASK.md) | Keep Laravel runtime cleanup working after new commits | — | done | [TASK-00040](00040-TASK.md) | https://github.com/johnnickell/project-laravel/pull/75 |
| 1 | [TASK-00049](00049-TASK.md) | Delegate Laravel task environments and CI setup to Agent OS | — | done | [TASK-00040](00040-TASK.md), [TASK-00044](00044-TASK.md) | https://github.com/johnnickell/project-laravel/pull/86 |
| 1 | [TASK-00053](00053-TASK.md) | Simplify Laravel admin session admission and dispatch | — | done | [TASK-00017](00017-TASK.md) | https://github.com/johnnickell/project-laravel/pull/97 |
| 2 | [TASK-00010](00010-TASK.md) | Bind Laravel Workflows and Canonical Evidence | [TICKET-00013](../tickets/00013-TICKET.md) | done | [TASK-00009](00009-TASK.md) | https://github.com/johnnickell/project-laravel/pull/35 |
| 2 | [TASK-00038](00038-TASK.md) | Assign Laravel backlog testing and evidence collection to the QA agent | — | done | — | https://github.com/johnnickell/project-laravel/pull/60 |
| 3 | [TASK-00011](00011-TASK.md) | Adopt Prospective Acceptance and Closeout Rules | [TICKET-00014](../tickets/00014-TICKET.md) | done | — | https://github.com/johnnickell/project-laravel/pull/36 |
| 4 | [TASK-00014](00014-TASK.md) | Enforce Shared Admission for Admin Session Operations | [TICKET-00008](../tickets/00008-TICKET.md) | done | — | https://github.com/johnnickell/project-laravel/pull/37 |
| 4 | [TASK-00034](00034-TASK.md) | Prevent Laravel run evidence from escaping its owning run | — | done | [TASK-00033](00033-TASK.md) | https://github.com/johnnickell/project-laravel/pull/55 |
| 5 | [TASK-00015](00015-TASK.md) | Provide Checkout-Local PostgreSQL and a Disposable Test Database | [TICKET-00009](../tickets/00009-TICKET.md) | done | — | https://github.com/johnnickell/project-laravel/pull/38 |
| 6 | [TASK-00016](00016-TASK.md) | Persist Admin Session Authority and Revoke with Atomic Audit | [TICKET-00009](../tickets/00009-TICKET.md) | done | [TASK-00014](00014-TASK.md), [TASK-00015](00015-TASK.md) | https://github.com/johnnickell/project-laravel/pull/39 |
| 6 | [TASK-00048](00048-TASK.md) | Qualify Common 2 and AccessControl together in Laravel | [TICKET-00003](../tickets/00003-TICKET.md) | done | — | https://github.com/johnnickell/project-laravel/pull/79 |
| 7 | [TASK-00017](00017-TASK.md) | Deliver the Protected Admin Session API | [TICKET-00010](../tickets/00010-TICKET.md) | done | [TASK-00016](00016-TASK.md) | https://github.com/johnnickell/project-laravel/pull/42 |
| 7 | [TASK-00027](00027-TASK.md) | Align Laravel Adapter namespaces with their framework roles | — | done | [TASK-00017](00017-TASK.md) | https://github.com/johnnickell/project-laravel/pull/44 |
| 7 | [TASK-00031](00031-TASK.md) | Keep Git-Ignored Files Out of the Build Source Fingerprint | — | done | — | https://github.com/johnnickell/project-laravel/pull/48 |
| 8 | [TASK-00018](00018-TASK.md) | Bootstrap the First Admin and Deliver Their Invitation | [TICKET-00015](../tickets/00015-TICKET.md) | done | [TASK-00017](00017-TASK.md) | https://github.com/johnnickell/project-laravel/pull/47 |
| 8 | [TASK-00030](00030-TASK.md) | Use Eloquent Repositories and Shared Message Buses in Laravel | — | done | [TASK-00018](00018-TASK.md), [TASK-00031](00031-TASK.md) | https://github.com/johnnickell/project-laravel/pull/49 |
| 8 | [TASK-00032](00032-TASK.md) | Simplify Laravel Session and First-Admin Entrypoints | — | done | [TASK-00030](00030-TASK.md) | https://github.com/johnnickell/project-laravel/pull/51 |
| 9 | [TASK-00019](00019-TASK.md) | Activate and Sign In to the Branded Laravel Workspace | [TICKET-00015](../tickets/00015-TICKET.md) | done | [TASK-00018](00018-TASK.md), [TASK-00030](00030-TASK.md), [TASK-00032](00032-TASK.md) | https://github.com/johnnickell/project-laravel/pull/59 |
| 10 | [TASK-00043](00043-TASK.md) | Adopt atomic Super Admin bootstrap through Artisan | [TICKET-00015](../tickets/00015-TICKET.md) | done | [TASK-00048](00048-TASK.md) | https://github.com/johnnickell/project-laravel/pull/90 |
| 11 | [TASK-00050](00050-TASK.md) | Use Fight Common for Laravel account input and form validation | [TICKET-00015](../tickets/00015-TICKET.md) | done | [TASK-00043](00043-TASK.md) | https://github.com/johnnickell/project-laravel/pull/95 |
| 12 | [TASK-00051](00051-TASK.md) | Simplify first administrator setup to one Artisan command | [TICKET-00015](../tickets/00015-TICKET.md) | done | [TASK-00043](00043-TASK.md) | https://github.com/johnnickell/project-laravel/pull/93 |
| — | [TASK-00002](00002-TASK.md) | Establish the Canonical Full-Stack Laravel Starter Foundation | [TICKET-00001](../tickets/00001-TICKET.md) | done | — | — |
| — | [TASK-00003](00003-TASK.md) | Adopt Fight Common 1.2 | [TICKET-00002](../tickets/00002-TICKET.md) | done | — | — |
| — | [TASK-00004](00004-TASK.md) | Establish the Canonical Laravel Pre-Submit Quality Gate | [TICKET-00004](../tickets/00004-TICKET.md) | done | — | https://github.com/johnnickell/project-laravel/pull/7 |
| — | [TASK-00005](00005-TASK.md) | Re-certify Rewritten Fight Common Candidate | [TICKET-00005](../tickets/00005-TICKET.md) | done | — | — |
| — | [TASK-00052](00052-TASK.md) | Close the Laravel Unit coverage baseline gap | — | done | — | https://github.com/johnnickell/project-laravel/pull/93 |
<!-- /planning:tasks -->

## Historical delivery

TASK-00006/TICKET-00012 delivered Common 1.4.0 / AccessControl 0.8.0 through
[PR #13](https://github.com/johnnickell/project-laravel/pull/13), merged at `3fa576d` on 2026-10-24.
Its [current completion notes](00006-TASK.md#completion-notes) retain acceptance and hosted-delivery provenance;
the earlier delivery-pending checkpoints do not request another Land cycle. TASK-00001's PR #10 merged at
`f13a727`; TASK-00007's PR #14 merged at `5d02edc`. Their runtime and acceptance evidence is unchanged.
TASK-00008's planning-synchronization repair merged through [PR #15](https://github.com/johnnickell/project-laravel/pull/15)
at `54a071d` on 2026-10-24; its [current completion notes](00008-TASK.md#current-acceptance-and-delivery-handoff)
retain acceptance identities and merge evidence. Its earlier awaiting-merge checkpoint is historical, not a current action.
TASK-00009's PR #18 merged into develop at `8b372b3` on 2026-10-25; its
[delivery reconciliation](00009-TASK.md#delivery-reconciliation--pr-18) records the published-head/merge/local-HEAD
ancestry and retirement of the ended publication marker. Its earlier draft/delivery-pending note is historical.
Composer advisories remain unresolved. The separate CLI entrypoint finding is addressed by the current
disposable-command lifecycle change; no deployment, release or successor-gate implementation is claimed.

TASK-00002–TASK-00005 carry already completed implementation evidence migrated from the old executable tickets.
Their generated Recently Done placement reflects retained `done` status, not a claim of recent execution or
fresh independent acceptance. See [the identity map](../MIGRATION.md); there is no legacy ticket execution board.
