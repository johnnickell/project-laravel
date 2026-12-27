# Roadmap

## Current release priority

Wire the atomic operation into Artisan in [TASK-00043](tasks/00043-TASK.md).

Use Common v2.1.0 and AccessControl v0.13.0 together in the [BootstrapSuperAdmin implementation](tasks/00043-TASK.md).
Symfony goes first. Each host tests its native command as it ships. A separate qualification TASK or a
cross-host evidence report is no longer required. Existing database and authorization boundaries still apply.

After bootstrap, [use the shared validation exporter](tasks/00050-TASK.md) for existing account forms.

Follow the [AccessControl feature sequence](https://github.com/johnnickell/fight-access-control/blob/develop/planning/epics/00022-EPIC.md)
one operation at a time through v1.0.0. Next come invitations and activation. Create work only for a real gap.

[Previous release plan and decisions](https://github.com/johnnickell/project-laravel/blob/1f0534e7b0f3effc770ea5e0f97b7cd9c51dd2ca/planning/ROADMAP.md)

## Route to 1.0

Use the [current release priority](#current-release-priority).

## Current execution

<!-- planning:execution -->
| Route | TASK | Title | Status | Readiness |
| --- | --- | --- | --- | --- |
| Ready Frontier | [TASK-00043](tasks/00043-TASK.md) | Adopt atomic Super Admin bootstrap through Artisan | ready-for-agent | — |
<!-- /planning:execution -->

## EPIC status

<!-- planning:epics -->
| ID | Title | Status | Parent | Blocked by |
| --- | --- | --- | --- | --- |
| [EPIC-00001](epics/00001-EPIC.md) | Align the Laravel Application Foundation and Shared Authorization | in-progress | — | — |
<!-- /planning:epics -->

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
