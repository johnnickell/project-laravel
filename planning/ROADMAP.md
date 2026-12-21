# Roadmap

## Current execution

<!-- planning:execution -->
| Route | TASK | Title | Status | Readiness |
| --- | --- | --- | --- | --- |
| Needs Info | [TASK-00028](tasks/00028-TASK.md) | Run one shared Laravel quality gate locally and in CI | needs-info | — |
| Needs Info | [TASK-00049](tasks/00049-TASK.md) | Delegate Laravel task environments and CI setup to Agent OS | needs-info | — |
| Needs Info | [TASK-00042](tasks/00042-TASK.md) | Delegate Laravel v3 ingress lifecycle to the Fight supplier | needs-info | — |
| Needs Info | [TASK-00043](tasks/00043-TASK.md) | Adopt atomic Super Admin bootstrap through Artisan | needs-info | — |
| Needs Info | [TASK-00020](tasks/00020-TASK.md) | Recover a Password and Manage Personal Sessions | needs-info | TASK-00043 |
| Needs Info | [TASK-00022](tasks/00022-TASK.md) | Administer Custom Roles and Inspect Permissions | needs-info | TASK-00021, TICKET-00016 (needs-info), TICKET-00015 |
| Needs Info | [TASK-00023](tasks/00023-TASK.md) | Administer Users, Role Assignments, and Sessions | needs-info | TASK-00022, TICKET-00016 (needs-info), TICKET-00015 |
| Needs Info | [TASK-00024](tasks/00024-TASK.md) | Issue and Recover Ordinary and Elevated Invitations | needs-info | TASK-00023, TICKET-00016 (needs-info), TICKET-00015 |
| Needs Info | [TASK-00035](tasks/00035-TASK.md) | Prevent stale Laravel planning reads after hosted activation | needs-info | — |
| Needs Info | [TASK-00045](tasks/00045-TASK.md) | Shorten Laravel Entry Guidance and Correct Current Facts | needs-info | TICKET-00017 (needs-info) |
| Needs Info | [TASK-00046](tasks/00046-TASK.md) | Consolidate Laravel Engineering and Operator Runbooks | needs-info | TICKET-00017 (needs-info) |
| Needs Info | [TASK-00047](tasks/00047-TASK.md) | Simplify Planning Templates and Label Historical Guidance | needs-info | TICKET-00017 (needs-info) |
| Ready Frontier | [TASK-00025](tasks/00025-TASK.md) | Preserve the Fight-enrolled HTTPS origin in Laravel | ready-for-agent | — |
<!-- /planning:execution -->

The [TASK Board](tasks/BOARD.md) owns execution order; validate routing with offline `./bin/planning-check`.
[Land closeout](CONVENTIONS.md#publication-closeout) owns exact live subject validation and eligible local
retirement, not a persistent delivery queue. Historical milestone notes below are not pending actions.

## In progress

<!-- planning:epics -->
| ID | Title | Status | Parent | Blocked by |
| --- | --- | --- | --- | --- |
| [EPIC-00001](epics/00001-EPIC.md) | Align the Laravel Application Foundation and Shared Authorization | in-progress | — | — |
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
EPIC-00001 remains open. The approved adoption split is recorded in
[TICKET-00013](tickets/00013-TICKET.md) (workflow/evidence binding) and [TICKET-00014](tickets/00014-TICKET.md)
(prospective closeout); both have accepted concrete requirements. TICKET-00013's complete two-TASK plan is approved:
TASK-00009 migrates naming and TASK-00010 delivers the workflow/report binding after TASK-00009. TICKET-00014's
complete single-TASK plan is approved as TASK-00011, with no TASK blockers. TASK plans for this selected slice
are complete; the TASK Board owns execution order. TASK-00009 delivered coherent naming and the approved local default-Build recommendation, independently
accepted with QA PASS and required hosted A proof; [PR #18](https://github.com/johnnickell/project-laravel/pull/18)
merged into develop at `8b372b3`. TASK-00009 retains verified published-head/merge/local-integration evidence;
its ended publication marker is retired.
TASK-00010 completed the [Laravel workflow binding](agents/workflow-binding.md), finishing TICKET-00013.
[TASK-00011](tasks/00011-TASK.md) completes TICKET-00014's separate prospective closeout policy.
TASK-00007 supplies standalone-bug planning support. TASK-00008's bounded routing/delivery
synchronization repair is delivered and merged through PR #15 at `54a071d`; its completion notes preserve acceptance and merge evidence.
Standalone [TASK-00012](tasks/00012-TASK.md) implements corrected merged/integrated handoff resolution and
explicit evidence-preserving reconciliation, ported from Fight Common. Its implementation is independently
accepted with behavioral QA PASS; the TASK's completion checkpoint preserves candidate/report provenance.
That checkpoint keeps publication and human merge separate; current delivery is verified in the actual PR and ignored evidence, not a Board queue.
These slices do not implement the entire amendment or authorize changing the harness provider.

[EPIC-00003](epics/00003-EPIC.md), formerly PRD-00002, preserves historical package/gate evidence and the
Common 2.0 requirement [TICKET-00003](tickets/00003-TICKET.md). EPIC-00001 supersedes continuing
certification and the self-provisioning gate design; historical success does not certify their replacements.

## Security maintenance

[TASK-00007](tasks/00007-TASK.md) is done for the independently accepted PHP/Node/NGINX container-baseline
repair and narrow standalone-bug planning support. QA-01 remains preserved as the prior-candidate finding; the
cycle-1 bounded build-cache cleanup was independently reviewed and affected QA passed on the repaired candidate.
Completion records accepted local delivery, not production deployment, release, merge, or resolution of existing
Composer advisories. It remains independent of successor-gate and package-upgrade work. Its excluded CLI
entrypoint finding is addressed by the current disposable-command lifecycle change; the original checkpoint remains history.

## Route to 1.0

1. Follow the [TASK Board](tasks/BOARD.md) for execution order. Preserve the existing gate until its
   replacement lands. The accepted foundation work does not implement the broader API/SPA scope approved through WF-009.
2. Finish current independent tooling on its own terms before the first product cutover.
   Prioritize [shared lifecycle and CI delegation](tasks/00049-TASK.md) once Agent OS ships the
   installed project command. Keep service readiness and storage policy in Laravel.
   [TASK-00028](tasks/00028-TASK.md) owns the shared PHP checks and hosted invocation; its approved
   [draft-first sequence](tasks/00028-TASK.md#decisions-and-coordination) still waits for the Engineer draft
   handoff after Review. [TASK-00029](tasks/00029-TASK.md) waits for that shared gate. Preserve the separate
   [planning activation](tasks/00035-TASK.md) and [ingress](tasks/00042-TASK.md) holds. This order does not
   override the Board or waive a prerequisite.
3. Use the accepted [package qualification](tasks/00048-TASK.md) for the first product cutover,
   [TASK-00043](tasks/00043-TASK.md) under [TICKET-00015](tickets/00015-TICKET.md).
   The exact published pair installs but needs Laravel adapter changes. Compare the pin with independently
   qualified Symfony TASK-00043 evidence before adoption. Keep the current first-admin procedure until
   independent Laravel verification proves Artisan parity.
   Reference-host evidence is not host acceptance. Keep other working account paths until their own parity is proven.
4. After bootstrap parity, pair the held account and administration use cases with their Access Control TASKs.
   The [account security slice](tasks/00020-TASK.md) and [administration requirement](tickets/00016-TICKET.md)
   name the required supplier evidence and remaining Laravel proof. Reuse the protected API and audit evidence
   from [TICKET-00010](tickets/00010-TICKET.md) where it matches. Do not duplicate implementation, assume a
   release or retire a plan before a concrete replacement covers its full scope. Keep private OpenAPI and
   Swagger [TASK-00021](tasks/00021-TASK.md) with Laravel, waiting on TASK-00020. TICKET-00016 still follows
   TICKET-00015; that edge protects the workspace and docs and does not put administration ahead of bootstrap.
   Future MCP can reuse authorization; no MCP server or full-platform rollout is part of this proof.


## Planning Frontier

<!-- planning:frontier -->
No decomposition frontier.
<!-- /planning:frontier -->

## Completed / Released

TASK-00001/TICKET-00006 are accepted at `03207b9` for the released-package consumer cutover and certification retirement.
The final-delivery review accepts `fbd110f`, and local develop includes PR #10's merge at `f13a727`.
This current routing reconciliation does not rewrite the original acceptance checkpoint or claim release/deployment.

[EPIC-00002](epics/00002-EPIC.md) preserves the completed governed starter foundation through TICKET-00001 and
TASK-00002. Historical Common adoption, gate and recertification are retained under TICKET-00002/TASK-00003,
TICKET-00004/TASK-00004 and TICKET-00005/TASK-00005. These records stay live and use the same hierarchy; no archive,
new verification, release or deployment is claimed by migrating them.
