# TASKs

TASKs are approved implementation slices under accepted requirements TICKETs, normally one PR each.
Approved standalone bugs may use `kind: bug` with an empty `ticket:`; see the same readiness rules below.
Use `_TASK_TEMPLATE.md` and the readiness rules in [planning conventions](../CONVENTIONS.md).
[BOARD.md](BOARD.md) is the canonical execution frontier; its generated summary owns current TASK selection.
Run offline `./bin/planning-check` before routing. [Land closeout](../CONVENTIONS.md#publication-closeout) owns
exact live own-PR validation and eligible local retirement; no persistent delivery queue or recurring post-merge chore.
Historical PR links and terminal status do not imply pending publication. Creating a TASK alone does not start
execution or select an implementation worktree.

<!-- planning:index -->
| ID | Title | Status | Parent | Blocked by |
| --- | --- | --- | --- | --- |
| [TASK-00001](00001-TASK.md) | Adopt Released Fight Packages and Retire Certification | done | [TICKET-00006](../tickets/00006-TICKET.md) | — |
| [TASK-00002](00002-TASK.md) | Establish the Canonical Full-Stack Laravel Starter Foundation | done | [TICKET-00001](../tickets/00001-TICKET.md) | — |
| [TASK-00003](00003-TASK.md) | Adopt Fight Common 1.2 | done | [TICKET-00002](../tickets/00002-TICKET.md) | — |
| [TASK-00004](00004-TASK.md) | Establish the Canonical Laravel Pre-Submit Quality Gate | done | [TICKET-00004](../tickets/00004-TICKET.md) | — |
| [TASK-00005](00005-TASK.md) | Re-certify Rewritten Fight Common Candidate | done | [TICKET-00005](../tickets/00005-TICKET.md) | — |
| [TASK-00006](00006-TASK.md) | Upgrade Fight Common to 1.4 and AccessControl to 0.8 | done | [TICKET-00012](../tickets/00012-TICKET.md) | [TASK-00001](00001-TASK.md) |
| [TASK-00007](00007-TASK.md) | Refresh vulnerable PHP, Node and NGINX container baselines | done | — | — |
| [TASK-00008](00008-TASK.md) | Keep planning routing and delivery handoffs synchronized | done | — | — |
| [TASK-00009](00009-TASK.md) | Adopt Agent OS Planning Identities | done | [TICKET-00013](../tickets/00013-TICKET.md) | — |
| [TASK-00010](00010-TASK.md) | Bind Laravel Workflows and Canonical Evidence | done | [TICKET-00013](../tickets/00013-TICKET.md) | [TASK-00009](00009-TASK.md) |
| [TASK-00011](00011-TASK.md) | Adopt Prospective Acceptance and Closeout Rules | done | [TICKET-00014](../tickets/00014-TICKET.md) | — |
| [TASK-00012](00012-TASK.md) | Resolve Integrated Delivery Handoffs Without Cleanup Requests | done | — | — |
| [TASK-00013](00013-TASK.md) | Protect Laravel dotenv overrides and document runtime configuration | needs-triage | — | [TASK-00030](00030-TASK.md), [TASK-00032](00032-TASK.md) |
| [TASK-00014](00014-TASK.md) | Enforce Shared Admission for Admin Session Operations | done | [TICKET-00008](../tickets/00008-TICKET.md) | — |
| [TASK-00015](00015-TASK.md) | Provide Checkout-Local PostgreSQL and a Disposable Test Database | done | [TICKET-00009](../tickets/00009-TICKET.md) | — |
| [TASK-00016](00016-TASK.md) | Persist Admin Session Authority and Revoke with Atomic Audit | done | [TICKET-00009](../tickets/00009-TICKET.md) | [TASK-00014](00014-TASK.md), [TASK-00015](00015-TASK.md) |
| [TASK-00017](00017-TASK.md) | Deliver the Protected Admin Session API | done | [TICKET-00010](../tickets/00010-TICKET.md) | [TASK-00016](00016-TASK.md) |
| [TASK-00018](00018-TASK.md) | Bootstrap the First Admin and Deliver Their Invitation | done | [TICKET-00015](../tickets/00015-TICKET.md) | [TASK-00017](00017-TASK.md) |
| [TASK-00019](00019-TASK.md) | Activate and Sign In to the Branded Laravel Workspace | done | [TICKET-00015](../tickets/00015-TICKET.md) | [TASK-00018](00018-TASK.md), [TASK-00030](00030-TASK.md), [TASK-00032](00032-TASK.md) |
| [TASK-00020](00020-TASK.md) | Recover a Password and Manage Personal Sessions | needs-info | [TICKET-00015](../tickets/00015-TICKET.md) | [TASK-00019](00019-TASK.md), [TASK-00043](00043-TASK.md) |
| [TASK-00021](00021-TASK.md) | Provide Private API Documentation in the Workspace | ready-for-agent | [TICKET-00015](../tickets/00015-TICKET.md) | [TASK-00020](00020-TASK.md) |
| [TASK-00022](00022-TASK.md) | Administer Custom Roles and Inspect Permissions | needs-info | [TICKET-00016](../tickets/00016-TICKET.md) | [TASK-00021](00021-TASK.md) |
| [TASK-00023](00023-TASK.md) | Administer Users, Role Assignments, and Sessions | needs-info | [TICKET-00016](../tickets/00016-TICKET.md) | [TASK-00022](00022-TASK.md) |
| [TASK-00024](00024-TASK.md) | Issue and Recover Ordinary and Elevated Invitations | needs-info | [TICKET-00016](../tickets/00016-TICKET.md) | [TASK-00023](00023-TASK.md) |
| [TASK-00025](00025-TASK.md) | Preserve the Fight-enrolled HTTPS origin in Laravel | ready-for-agent | — | [TASK-00030](00030-TASK.md), [TASK-00032](00032-TASK.md) |
| [TASK-00026](00026-TASK.md) | Repair Laravel formatting and architecture checks for owned PHP | done | — | — |
| [TASK-00027](00027-TASK.md) | Align Laravel Adapter namespaces with their framework roles | done | — | [TASK-00017](00017-TASK.md) |
| [TASK-00028](00028-TASK.md) | Run one shared Laravel quality gate locally and in CI | needs-info | [TICKET-00011](../tickets/00011-TICKET.md) | [TASK-00030](00030-TASK.md), [TASK-00032](00032-TASK.md) |
| [TASK-00029](00029-TASK.md) | Run the local quality gate in the selected Compose stack | ready-for-agent | [TICKET-00007](../tickets/00007-TICKET.md) | [TASK-00028](00028-TASK.md) |
| [TASK-00030](00030-TASK.md) | Use Eloquent Repositories and Shared Message Buses in Laravel | done | — | [TASK-00018](00018-TASK.md), [TASK-00031](00031-TASK.md) |
| [TASK-00031](00031-TASK.md) | Keep Git-Ignored Files Out of the Build Source Fingerprint | done | — | — |
| [TASK-00032](00032-TASK.md) | Simplify Laravel Session and First-Admin Entrypoints | done | — | [TASK-00030](00030-TASK.md) |
| [TASK-00033](00033-TASK.md) | Prevent the main Laravel API mount from holding isolated cleanup | done | — | — |
| [TASK-00034](00034-TASK.md) | Prevent Laravel run evidence from escaping its owning run | done | — | [TASK-00033](00033-TASK.md) |
| [TASK-00035](00035-TASK.md) | Prevent stale Laravel planning reads after hosted activation | needs-info | — | [TASK-00033](00033-TASK.md) |
| [TASK-00036](00036-TASK.md) | Preserve Laravel receipt links during historical run cleanup | ready-for-agent | — | [TASK-00034](00034-TASK.md) |
| [TASK-00037](00037-TASK.md) | Prevent uncertain bind resolution from authorizing Laravel cleanup | wontfix | — | — |
| [TASK-00038](00038-TASK.md) | Assign Laravel backlog testing and evidence collection to the QA agent | done | — | — |
| [TASK-00040](00040-TASK.md) | Fix Laravel bind retirement with the shared PHP tools | done | — | — |
| [TASK-00041](00041-TASK.md) | Replace outdated Laravel CLI and FPM images with PHP 8.5.14 | done | — | — |
| [TASK-00042](00042-TASK.md) | Delegate Laravel v3 ingress lifecycle to the Fight supplier | needs-info | — | [TASK-00040](00040-TASK.md) |
| [TASK-00043](00043-TASK.md) | Adopt atomic Super Admin bootstrap through Artisan | needs-info | [TICKET-00015](../tickets/00015-TICKET.md) | [TASK-00048](00048-TASK.md) |
| [TASK-00044](00044-TASK.md) | Keep Laravel runtime cleanup working after new commits | done | — | [TASK-00040](00040-TASK.md) |
| [TASK-00045](00045-TASK.md) | Shorten Laravel Entry Guidance and Correct Current Facts | needs-info | [TICKET-00017](../tickets/00017-TICKET.md) | — |
| [TASK-00046](00046-TASK.md) | Consolidate Laravel Engineering and Operator Runbooks | needs-info | [TICKET-00017](../tickets/00017-TICKET.md) | — |
| [TASK-00047](00047-TASK.md) | Simplify Planning Templates and Label Historical Guidance | needs-info | [TICKET-00017](../tickets/00017-TICKET.md) | — |
| [TASK-00048](00048-TASK.md) | Qualify Common 2 and AccessControl together in Laravel | done | [TICKET-00003](../tickets/00003-TICKET.md) | — |
| [TASK-00049](00049-TASK.md) | Delegate Laravel task environments and CI setup to Agent OS | ready-for-agent | — | [TASK-00040](00040-TASK.md), [TASK-00044](00044-TASK.md) |
<!-- /planning:index -->
