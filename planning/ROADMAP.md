# Roadmap

## Current execution

<!-- planning:execution -->
| Route | TASK | Title | Status | Readiness |
| --- | --- | --- | --- | --- |
| Needs Info | [TASK-00025](tasks/00025-TASK.md) | Preserve the Fight-enrolled HTTPS origin in Laravel | needs-info | — |
| Ready Frontier | [TASK-00010](tasks/00010-TASK.md) | Bind Laravel Workflows and Canonical Evidence | ready-for-agent | — |
<!-- /planning:execution -->

The [TASK Board](tasks/BOARD.md) owns execution order; validate routing with offline `./bin/planning-check`.
[Land closeout](CONVENTIONS.md#publication-closeout) owns exact live subject validation and eligible local
retirement, not a persistent delivery queue. Historical milestone notes below are not pending actions.

## In progress

<!-- planning:epics -->
| ID | Title | Status | Parent | Blocked by |
| --- | --- | --- | --- | --- |
| [EPIC-00001](epics/00001-EPIC.md) | Align the Laravel Application Foundation and Shared Authorization | in-progress | — | — |
| [EPIC-00003](epics/00003-EPIC.md) | Fight Common Version Adoption and Support Evidence | in-progress | — | — |
<!-- /planning:epics -->

All non-archived planning now uses EPIC → TICKET → TASK. The [migration map](MIGRATION.md) preserves old
identities, source snapshots and historical evidence; no live legacy execution tier or second Board remains.

[EPIC-00001](epics/00001-EPIC.md) owns the application-consumer direction and shared authorization foundation.
[TASK-00001](tasks/00001-TASK.md) delivered released packages/certification retirement and the planning
migration through [PR #10](https://github.com/johnnickell/project-laravel/pull/10). Local develop contains its
merge at `f13a727`; the canonical independent review accepts final-delivery candidate `fbd110f`, retaining
implementation acceptance at `03207b9`. Earlier tracked delivery-pending notes are historical checkpoints.

The maintainer approved [broad Agent OS adoption with Laravel exceptions](epics/00001-EPIC.md#approved-broad-adoption-amendment--2026-10-24)
on 2026-10-24. [TICKET-00012](tickets/00012-TICKET.md) / [TASK-00006](tasks/00006-TASK.md) delivered the first
slice: Common 1.4.0 / AccessControl 0.8.0, independently accepted at `4afe8af` with behavioral QA PASS.
Required hosted delivery proof passed for reconciled published head `a93e222` under the maintainer-approved
identical-tree merge-candidate contract; PR #13 merged into develop at `3fa576d`. See the TASK's completion
notes for provenance. Neither Land nor another review cycle remains pending for that slice.
EPIC-00001 remains open. The approved remaining adoption split is recorded in
[TICKET-00013](tickets/00013-TICKET.md) (workflow/evidence binding) and [TICKET-00014](tickets/00014-TICKET.md)
(prospective closeout); both have accepted concrete requirements. TICKET-00013's complete two-TASK plan is approved:
TASK-00009 migrates naming and TASK-00010 delivers the workflow/report binding after TASK-00009. TICKET-00014's
complete single-TASK plan is approved as TASK-00011, with no TASK blockers. TASK plans for this selected slice
are complete; the TASK Board owns execution order. TASK-00009 delivered coherent naming and the approved local default-Build recommendation, independently
accepted with QA PASS and required hosted A proof; [PR #18](https://github.com/johnnickell/project-laravel/pull/18)
merged into develop at `8b372b3`. TASK-00009 retains verified published-head/merge/local-integration evidence;
its ended publication marker is retired.
The [Laravel workflow binding](agents/workflow-binding.md) maps shared workflows and evidence to the target.
TASK-00011 separately owns the general closeout rollout. TASK-00007 supplies standalone-bug planning support. TASK-00008's bounded routing/delivery
synchronization repair is delivered and merged through PR #15 at `54a071d`; its completion notes preserve acceptance and merge evidence.
Standalone [TASK-00012](tasks/00012-TASK.md) implements corrected merged/integrated handoff resolution and
explicit evidence-preserving reconciliation, ported from Fight Common. Its implementation is independently
accepted with behavioral QA PASS; the TASK's completion checkpoint preserves candidate/report provenance.
That checkpoint keeps publication and human merge separate; current delivery is verified in the actual PR and ignored evidence, not a Board queue.
These slices do not implement the entire amendment or authorize changing the harness provider.

[EPIC-00003](epics/00003-EPIC.md), formerly PRD-00002, preserves historical package/gate evidence and the
unresolved Common 2.0 requirement [TICKET-00003](tickets/00003-TICKET.md). EPIC-00001 supersedes continuing
certification and the self-provisioning gate design; historical success does not certify their replacements.

## Security maintenance

[TASK-00007](tasks/00007-TASK.md) is done for the independently accepted PHP/Node/NGINX container-baseline
repair and narrow standalone-bug planning support. QA-01 remains preserved as the prior-candidate finding; the
cycle-1 bounded build-cache cleanup was independently reviewed and affected QA passed on the repaired candidate.
Completion records accepted local delivery, not production deployment, release, merge, or resolution of existing
Composer advisories. It remains independent of successor-gate and package-upgrade work. Its excluded CLI
entrypoint finding is addressed by the current disposable-command lifecycle change; the original checkpoint remains history.

## Route to 1.0

1. Follow the [TASK Board](tasks/BOARD.md) for execution of the fully planned adoption slice:
   [TICKET-00013](tickets/00013-TICKET.md)'s [TASK-00009](tasks/00009-TASK.md) and dependent
   [TASK-00010](tasks/00010-TASK.md), plus [TICKET-00014](tickets/00014-TICKET.md)'s independent
   [TASK-00011](tasks/00011-TASK.md). No further child decomposition remains in these accepted splits; no
   acceptance is claimed for unfinished work. TASK-00009 delivered the naming migration while preserving numeric
   suffixes and history; TASK-00010 owns the Laravel workflow binding. Account for delivered standalone-bug support and
   bounded planning synchronization without duplicating them. Preserve the existing gate until its replacement lands. This
   explicitly selected foundation slice does not complete the broader API/SPA map's decisions or EPIC handoff.
2. Reconcile the successor-gate requirements in [TICKET-00007](tickets/00007-TICKET.md) and
   [TICKET-00011](tickets/00011-TICKET.md): exact Unit-only versus all-suite coverage, Covers annotations, PHPCS
   standard, production-install inspection and explicit CI setup/lifecycle. Both scopes remain preserved;
   neither is ready for TASK decomposition until the policy is settled. TICKET-00006's prerequisite is now satisfied.
3. Reconcile the requirements for the approved admin session list/revoke journey under
   [TICKET-00008](tickets/00008-TICKET.md), [TICKET-00009](tickets/00009-TICKET.md), and [TICKET-00010](tickets/00010-TICKET.md).
   The first two still block the protected HTTP proof; the general successor gate does not. Use the current build
   and exact Unit-only evidence. The approved [WF-009 handoff](wayfinder/tickets/WF-009-capability-spine-handoff.md)
   routes the full adoption through [TICKET-00015](tickets/00015-TICKET.md) and [TICKET-00016](tickets/00016-TICKET.md).
   [TASK-00014](tasks/00014-TASK.md) owns admission; [TASK-00015](tasks/00015-TASK.md) and
   [TASK-00016](tasks/00016-TASK.md) own PostgreSQL setup and persistence. [TASK-00017](tasks/00017-TASK.md) owns the
   HTTP proof. [TICKET-00015](tickets/00015-TICKET.md) and [TICKET-00016](tickets/00016-TICKET.md) have approved
   workspace and administration TASKs. The bounded adoption is decomposed; the TASK Board routes execution.
   Future MCP can reuse authorization, but no MCP server
   or full-platform rollout is part of the first proof.
4. Revisit Common 2.0 only after its owning migration authority exists. No application release version is selected.

## Planning Frontier

<!-- planning:frontier -->
| Record | Status | Next planning action |
| --- | --- | --- |
| [TICKET-00003](tickets/00003-TICKET.md) | needs-info | Resolve the record's named decisions before decomposition. |
| [TICKET-00007](tickets/00007-TICKET.md) | needs-info | Resolve the record's named decisions before decomposition. |
| [TICKET-00011](tickets/00011-TICKET.md) | needs-info | Resolve the record's named decisions before decomposition. |
<!-- /planning:frontier -->

## Completed / Released

TASK-00001/TICKET-00006 are accepted at `03207b9` for the released-package consumer cutover and certification retirement.
The final-delivery review accepts `fbd110f`, and local develop includes PR #10's merge at `f13a727`.
This current routing reconciliation does not rewrite the original acceptance checkpoint or claim release/deployment.

[EPIC-00002](epics/00002-EPIC.md) preserves the completed governed starter foundation through TICKET-00001 and
TASK-00002. Historical Common adoption, gate and recertification are retained under TICKET-00002/TASK-00003,
TICKET-00004/TASK-00004 and TICKET-00005/TASK-00005. These records stay live and use the same hierarchy; no archive,
new verification, release or deployment is claimed by migrating them.
