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

The maintainer approved broad Agent OS adoption with Laravel-native exceptions in
[EPIC-00001's amendment](../epics/00001-EPIC.md#approved-broad-adoption-amendment--2026-10-24).
The remaining adoption split is approved in [TICKET-00013](../tickets/00013-TICKET.md) (workflow/evidence binding)
and [TICKET-00014](../tickets/00014-TICKET.md) (prospective closeout). TICKET-00013's complete two-TASK plan is approved:
TASK-00009 adopts Agent OS naming, and dependent TASK-00010 delivers the workflow/report binding. TICKET-00014's
complete single-TASK plan is approved as TASK-00011, with no TASK blockers. TASK decomposition is complete for
this selected adoption slice. TASK-00009's naming migration and approved local default-Build routing clarification
are independently accepted and merged through PR #18; its completion notes preserve delivery provenance. Workflow binding and general closeout
rollout remain unimplemented. See [implementation routing](../CONVENTIONS.md#implementation-routing) for recommendations and authority limits. The broader Wayfinder map stays Active with its earlier
planning phases unfinished. Current execution is derived below.
Separately, the maintainer must reconcile
[TICKET-00007](../tickets/00007-TICKET.md)/[TICKET-00011](../tickets/00011-TICKET.md) gate policies before those TASKs.
The shared real journey/permission decisions for TICKET-00008/TICKET-00009/TICKET-00010 remain open; preserve dependency edges.
See the [Roadmap](../ROADMAP.md) for the current planning handoff. Standalone TASK-00012 delivered the independently
accepted port of Fight Common's merged/integrated delivery resolution and evidence-preserving reconciliation,
with behavioral QA PASS. Its completion checkpoint preserves provenance; publication and merge remain separate.
This historical tooling checkpoint does not implement the broader binding/closeout rollout. Its delivery queue
and reconciliation duties are retired under [publication closeout](../CONVENTIONS.md#publication-closeout).
Current execution is derived below; acceptance/publication checkpoints remain historical evidence in owning records.

<!-- planning:next -->
| Route | TASK | Title | Status | Readiness |
| --- | --- | --- | --- | --- |
| Ready Frontier | [TASK-00010](00010-TASK.md) | Bind Laravel Workflows and Canonical Evidence | ready-for-agent | — |
<!-- /planning:next -->

## Wayfinder Review

[Complete Laravel AccessControl API and SPA](../wayfinder/complete-access-control-api-and-spa-map.md) remains
Active. Its first review target is [WF-001](../wayfinder/tickets/WF-001-development-runtime-topology.md).
That environment-first frontier is not an implementation TASK. WF-002's full capability inventory remains open
on the installed package baseline; neither the map nor any WF decision closes with this migration.

<!-- planning:tasks -->
## Active Work

No TASKs.

## Ready Frontier

| Order | TASK | Title | Parent TICKET | Status | Blocked by / readiness | PR |
| --- | --- | --- | --- | --- | --- | --- |
| 2 | [TASK-00010](00010-TASK.md) | Bind Laravel Workflows and Canonical Evidence | [TICKET-00013](../tickets/00013-TICKET.md) | ready-for-agent | [TASK-00009](00009-TASK.md) | — |
| 3 | [TASK-00011](00011-TASK.md) | Adopt Prospective Acceptance and Closeout Rules | [TICKET-00014](../tickets/00014-TICKET.md) | ready-for-agent | — | — |

## Waiting

No TASKs.

## Needs Info

No TASKs.

## Human Action

No TASKs.

## Needs Triage

| Order | TASK | Title | Parent TICKET | Status | Blocked by / readiness | PR |
| --- | --- | --- | --- | --- | --- | --- |
| — | [TASK-00013](00013-TASK.md) | Protect Laravel dotenv overrides and document runtime configuration | — | needs-triage | — | — |

## Recently Done

| Order | TASK | Title | Parent TICKET | Status | Blocked by / readiness | PR |
| --- | --- | --- | --- | --- | --- | --- |
| 1 | [TASK-00001](00001-TASK.md) | Adopt Released Fight Packages and Retire Certification | [TICKET-00006](../tickets/00006-TICKET.md) | done | — | https://github.com/johnnickell/project-laravel/pull/10 |
| 1 | [TASK-00006](00006-TASK.md) | Upgrade Fight Common to 1.4 and AccessControl to 0.8 | [TICKET-00012](../tickets/00012-TICKET.md) | done | [TASK-00001](00001-TASK.md) | https://github.com/johnnickell/project-laravel/pull/13 |
| 1 | [TASK-00007](00007-TASK.md) | Refresh vulnerable PHP, Node and NGINX container baselines | — | done | — | https://github.com/johnnickell/project-laravel/pull/14 |
| 1 | [TASK-00008](00008-TASK.md) | Keep planning routing and delivery handoffs synchronized | — | done | — | https://github.com/johnnickell/project-laravel/pull/15 |
| 1 | [TASK-00009](00009-TASK.md) | Adopt Agent OS Planning Identities | [TICKET-00013](../tickets/00013-TICKET.md) | done | — | https://github.com/johnnickell/project-laravel/pull/18 |
| 1 | [TASK-00012](00012-TASK.md) | Resolve Integrated Delivery Handoffs Without Cleanup Requests | — | done | — | https://github.com/johnnickell/project-laravel/pull/19 |
| — | [TASK-00002](00002-TASK.md) | Establish the Canonical Full-Stack Laravel Starter Foundation | [TICKET-00001](../tickets/00001-TICKET.md) | done | — | — |
| — | [TASK-00003](00003-TASK.md) | Adopt Fight Common 1.2 | [TICKET-00002](../tickets/00002-TICKET.md) | done | — | — |
| — | [TASK-00004](00004-TASK.md) | Establish the Canonical Laravel Pre-Submit Quality Gate | [TICKET-00004](../tickets/00004-TICKET.md) | done | — | https://github.com/johnnickell/project-laravel/pull/7 |
| — | [TASK-00005](00005-TASK.md) | Re-certify Rewritten Fight Common Candidate | [TICKET-00005](../tickets/00005-TICKET.md) | done | — | — |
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
fresh independent acceptance. Common 2.0 remains an unresolved requirement under TICKET-00003/EPIC-00003, with no
executable TASK. See [the identity map](../MIGRATION.md); there is no legacy ticket execution board.
