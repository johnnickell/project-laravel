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
| [TASK-00001](archive/00001-TASK.md) | Adopt Released Fight Packages and Retire Certification | done | [TICKET-00006](../tickets/archive/00006-TICKET.md) | — |
| [TASK-00002](archive/00002-TASK.md) | Establish the Canonical Full-Stack Laravel Starter Foundation | done | [TICKET-00001](../tickets/archive/00001-TICKET.md) | — |
| [TASK-00003](archive/00003-TASK.md) | Adopt Fight Common 1.2 | done | [TICKET-00002](../tickets/archive/00002-TICKET.md) | — |
| [TASK-00004](archive/00004-TASK.md) | Establish the Canonical Laravel Pre-Submit Quality Gate | done | [TICKET-00004](../tickets/archive/00004-TICKET.md) | — |
| [TASK-00005](archive/00005-TASK.md) | Re-certify Rewritten Fight Common Candidate | done | [TICKET-00005](../tickets/archive/00005-TICKET.md) | — |
| [TASK-00006](archive/00006-TASK.md) | Upgrade Fight Common to 1.4 and AccessControl to 0.8 | done | [TICKET-00012](../tickets/archive/00012-TICKET.md) | [TASK-00001](archive/00001-TASK.md) |
| [TASK-00007](archive/00007-TASK.md) | Refresh vulnerable PHP, Node and NGINX container baselines | done | — | — |
| [TASK-00008](archive/00008-TASK.md) | Keep planning routing and delivery handoffs synchronized | done | — | — |
| [TASK-00009](archive/00009-TASK.md) | Adopt Agent OS Planning Identities | done | [TICKET-00013](../tickets/archive/00013-TICKET.md) | — |
| [TASK-00010](archive/00010-TASK.md) | Bind Laravel Workflows and Canonical Evidence | done | [TICKET-00013](../tickets/archive/00013-TICKET.md) | [TASK-00009](archive/00009-TASK.md) |
| [TASK-00011](archive/00011-TASK.md) | Adopt Prospective Acceptance and Closeout Rules | done | [TICKET-00014](../tickets/archive/00014-TICKET.md) | — |
| [TASK-00012](archive/00012-TASK.md) | Resolve Integrated Delivery Handoffs Without Cleanup Requests | done | — | — |
| [TASK-00014](archive/00014-TASK.md) | Enforce Shared Admission for Admin Session Operations | done | [TICKET-00008](../tickets/archive/00008-TICKET.md) | — |
| [TASK-00015](archive/00015-TASK.md) | Provide Checkout-Local PostgreSQL and a Disposable Test Database | done | [TICKET-00009](../tickets/archive/00009-TICKET.md) | — |
| [TASK-00016](archive/00016-TASK.md) | Persist Admin Session Authority and Revoke with Atomic Audit | done | [TICKET-00009](../tickets/archive/00009-TICKET.md) | [TASK-00014](archive/00014-TASK.md), [TASK-00015](archive/00015-TASK.md) |
| [TASK-00017](archive/00017-TASK.md) | Deliver the Protected Admin Session API | done | [TICKET-00010](../tickets/archive/00010-TICKET.md) | [TASK-00016](archive/00016-TASK.md) |
| [TASK-00018](archive/00018-TASK.md) | Bootstrap the First Admin and Deliver Their Invitation | done | [TICKET-00015](../tickets/archive/00015-TICKET.md) | [TASK-00017](archive/00017-TASK.md) |
| [TASK-00019](archive/00019-TASK.md) | Activate and Sign In to the Branded Laravel Workspace | done | [TICKET-00015](../tickets/archive/00015-TICKET.md) | [TASK-00018](archive/00018-TASK.md), [TASK-00030](archive/00030-TASK.md), [TASK-00032](archive/00032-TASK.md) |
| [TASK-00026](archive/00026-TASK.md) | Repair Laravel formatting and architecture checks for owned PHP | done | — | — |
| [TASK-00027](archive/00027-TASK.md) | Align Laravel Adapter namespaces with their framework roles | done | — | [TASK-00017](archive/00017-TASK.md) |
| [TASK-00030](archive/00030-TASK.md) | Use Eloquent Repositories and Shared Message Buses in Laravel | done | — | [TASK-00018](archive/00018-TASK.md), [TASK-00031](archive/00031-TASK.md) |
| [TASK-00031](archive/00031-TASK.md) | Keep Git-Ignored Files Out of the Build Source Fingerprint | done | — | — |
| [TASK-00032](archive/00032-TASK.md) | Simplify Laravel Session and First-Admin Entrypoints | done | — | [TASK-00030](archive/00030-TASK.md) |
| [TASK-00033](archive/00033-TASK.md) | Prevent the main Laravel API mount from holding isolated cleanup | done | — | — |
| [TASK-00034](archive/00034-TASK.md) | Prevent Laravel run evidence from escaping its owning run | done | — | [TASK-00033](archive/00033-TASK.md) |
| [TASK-00037](archive/00037-TASK.md) | Prevent uncertain bind resolution from authorizing Laravel cleanup | wontfix | — | — |
| [TASK-00038](archive/00038-TASK.md) | Assign Laravel backlog testing and evidence collection to the QA agent | done | — | — |
| [TASK-00040](archive/00040-TASK.md) | Fix Laravel bind retirement with the shared PHP tools | done | — | — |
| [TASK-00041](archive/00041-TASK.md) | Replace outdated Laravel CLI and FPM images with PHP 8.5.14 | done | — | — |
| [TASK-00043](archive/00043-TASK.md) | Adopt atomic Super Admin bootstrap through Artisan | done | [TICKET-00015](../tickets/archive/00015-TICKET.md) | [TASK-00048](archive/00048-TASK.md) |
| [TASK-00044](archive/00044-TASK.md) | Keep Laravel runtime cleanup working after new commits | done | — | [TASK-00040](archive/00040-TASK.md) |
| [TASK-00048](archive/00048-TASK.md) | Qualify Common 2 and AccessControl together in Laravel | done | [TICKET-00003](../tickets/archive/00003-TICKET.md) | — |
| [TASK-00049](archive/00049-TASK.md) | Delegate Laravel task environments and CI setup to Agent OS | done | — | [TASK-00040](archive/00040-TASK.md), [TASK-00044](archive/00044-TASK.md) |
| [TASK-00050](archive/00050-TASK.md) | Use Fight Common for Laravel account input and form validation | done | [TICKET-00015](../tickets/archive/00015-TICKET.md) | [TASK-00043](archive/00043-TASK.md) |
| [TASK-00051](archive/00051-TASK.md) | Simplify first administrator setup to one Artisan command | done | [TICKET-00015](../tickets/archive/00015-TICKET.md) | [TASK-00043](archive/00043-TASK.md) |
| [TASK-00052](archive/00052-TASK.md) | Close the Laravel Unit coverage baseline gap | done | — | — |
| [TASK-00053](00053-TASK.md) | Simplify Laravel admin session admission and dispatch | done | — | [TASK-00017](archive/00017-TASK.md) |
| [TASK-00054](00054-TASK.md) | Align Artisan bootstrap recovery with the shared invitation command | done | — | — |
| [TASK-00055](00055-TASK.md) | Adopt ordinary invitation issuance in Laravel | needs-info | [TICKET-00018](../tickets/00018-TICKET.md) | — |
| [TASK-00056](00056-TASK.md) | Adopt exact invitation delivery inspection in Laravel | needs-info | [TICKET-00019](../tickets/00019-TICKET.md) | — |
<!-- /planning:index -->
